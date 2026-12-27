<?php

declare(strict_types=1);

/*
 * This file is part of lcoy/retention-mail.
 *
 * Copyright (c) 2026 Lcoy.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Lcoy\RetentionMail;

use Flarum\User\User;
use Illuminate\Cache\NoLock;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\ConnectionInterface;
use Lcoy\RetentionMail\Campaign\Campaign;
use Lcoy\RetentionMail\Mail\CampaignMailer;
use Lcoy\RetentionMail\Mail\MailPayload;
use Lcoy\RetentionMail\Mail\SmtpGuard;
use Lcoy\RetentionMail\Model\SendLog;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Sends one campaign's due mail, under quota.
 *
 * The single executor lock serialises both campaigns: only one pass runs at
 * a time, so the send log's rolling-window counts are always up to date when
 * a batch size is picked. Per email the order is deliberate —
 *
 *   re-check the recipient's opt-out state,
 *   render,
 *   send,
 *   write the send_log row,
 *   update the campaign's dedup timestamp,
 *
 * — because a crash after the send but before any write would only cost a
 * duplicate mail, while the reverse order could lose progress entirely or
 * mark an email as sent that never went out.
 *
 * Rendering failures (a broken template, say) fail fast without retries —
 * they are deterministic, and retrying three times per recipient only slows
 * the batch down. Transport failures are classified by SmtpGuard: permanent
 * recipient errors are logged once and never retried; transient errors back
 * off (1s, 2s) up to three attempts; account-level failures (auth/locked,
 * provider rate limits or invalid custom SMTP config) trip a persisted global
 * cooldown and abort the pass.
 *
 * 发送节奏由 SendPacer 根据「全部启用活动的到期积压 + 当天剩余时间」实时
 * 计算：积压多时自动加速（最低到按分钟/小时/日限额折算出的硬安全间隔），
 * 积压少时平滑分摊并保留最长 5 分钟的单封间隔，避免集中发送或长期停滞。
 * 间隔包含不低于硬安全间隔的随机抖动，并跨调度运行参考上一封发送时间。
 * 单次运行还设有远小于任务超时的墙钟预算，长间隔分段执行不会被中途强杀。
 */
class BatchExecutor
{
    private const LOCK_KEY = 'lcoy-retention-mail:executor';
    private const LOCK_TTL_SECONDS = 600;
    /** 执行锁续期的最小间隔（秒）：TTL 600，每分钟续一次足够且不必逐封访问缓存 */
    private const LOCK_REFRESH_SECONDS = 60;
    private const SEND_ATTEMPTS = 3;
    /** 连续失败达到该数量即中止本次运行，避免 SMTP 宕机时把整份名单扫成失败日志 */
    private const MAX_CONSECUTIVE_FAILURES = 5;
    /** 单次运行时间预算（秒）：小于任务 timeout(900) 与锁 TTL(600)，到点有序收尾 */
    private const RUN_BUDGET_SECONDS = 540;

    /** 传输成功且两条入库记录都已提交 */
    private const RESULT_DELIVERED = 'delivered';
    /** 传输成功但入库失败：绝不重发，本次运行内跳过该收件人 */
    private const RESULT_UNRECORDED = 'unrecorded';
    /** 传输重试耗尽，已写入 failed 日志 */
    private const RESULT_FAILED = 'failed';
    /** 收件人层面的永久失败（地址不存在/被拒）：本次跳过，不计入 SMTP 连续故障 */
    private const RESULT_PERMANENT = 'permanent';
    /** 命中账号级故障（认证失败/被锁/服务商限流）：已进入全局冷却，立即中止本轮 */
    private const RESULT_BLOCKED = 'blocked';

    public function __construct(
        private readonly RateLimiter $rateLimiter,
        private readonly SendPacer $pacer,
        private readonly Backlog $backlog,
        private readonly CampaignMailer $mailer,
        private readonly CacheRepository $cache,
        private readonly LoggerInterface $logger,
        private readonly ConnectionInterface $db,
        private readonly SmtpGuard $guard,
    ) {
    }

    /**
     * @return array{sent: int, failed: int}
     */
    public function run(Campaign $campaign): array
    {
        // 活动在排队期间被管理员关闭：直接返回，避免对整份名单逐人复查跳过。
        if (! $campaign->isEnabled()) {
            return ['sent' => 0, 'failed' => 0];
        }

        // SMTP 账号级故障（被锁/限流）的全局冷却：冷却期内一次连接都不发起，
        // 避免持续撞接口把临时锁定拖成长期封禁。
        if ($this->guard->cooldownUntil() !== null) {
            return ['sent' => 0, 'failed' => 0];
        }

        $lock = $this->acquireLock();

        if ($lock === null) {
            return ['sent' => 0, 'failed' => 0];
        }

        try {
            // 等待执行锁期间其他进程可能刚触发冷却（例如后台测试邮件撞到账号被锁），
            // 拿到锁后再复查一次，避免带着刚生效的冷却继续发信。
            if ($this->guard->cooldownUntil() !== null) {
                return ['sent' => 0, 'failed' => 0];
            }

            return $this->drain($campaign, $lock);
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{sent: int, failed: int}
     */
    private function drain(Campaign $campaign, Lock $lock): array
    {
        $sent = 0;
        $failed = 0;
        // 本次运行中"尝试过但没发出去"的用户——仅他们需要显式排除：
        // 发送失败不消耗配额也不写去重时间戳，不排除会被后续批次反复
        // 选中；中途复查不过（运行中退订/关开关）的用户同理。而发送
        // 成功者由去重时间戳自然离开资格查询，无需在此重复罗列，因此
        // 名单只随问题用户增长，健康批次不会携带越来越长的 IN 列表。
        $skipUserIds = [];
        // 发送节奏由 SendPacer 根据全部启用活动的待发积压与当天剩余时间
        // 自适应计算，逐封执行；并参考上一封发送时间，让跨触发/积压任务
        // 之间也保持同样的安全间隔。全局积压只在取得执行锁后统计一次，
        // 本次运行内按实际推进量递减，不必逐封查库。
        $batchSize = $this->rateLimiter->batchSize();
        $pendingLeft = $this->backlog->pendingCount();
        $lastSent = $this->rateLimiter->lastSentAt();
        // send_log.sent_at 只精确到秒：实际发送可能发生在这 1 秒内的最后一刻。
        // 按「该秒 + 1」作为上一封的最晚发送时间，宁可多等不到 1 秒，也不
        // 因跨触发时低估间隔而让实际发送快于后台配置的安全节奏。
        $lastAttemptAt = $lastSent === null ? null : (float) $lastSent->getTimestamp() + 1.0;
        $runStartedAt = microtime(true);
        // 配额进入循环只读一次（在锁内，避免锁外预检查重复跑一次窗口聚合），
        // 之后按实际送达数本地递减（见下方）。
        $remaining = $this->rateLimiter->remaining();
        $consecutiveFailures = 0;
        $aborted = false;
        $abortedByTransport = false;
        $guardTripped = false;
        $stoppedByBudget = false;
        $lastLockRefresh = time();

        // 运行中管理员关闭活动时及时停手，不继续逐批取人再逐个跳过。
        while ($remaining > 0 && $campaign->isEnabled()) {
            $allowed = min($batchSize, $remaining);
            $recipients = $campaign->recipients($allowed, array_keys($skipUserIds));

            if ($recipients->isEmpty()) {
                break;
            }

            $fullBatch = $recipients->count() >= $allowed;
            $batchSent = 0;

            foreach ($recipients as $user) {
                // 慢速 SMTP 重试下整批可能接近锁的 TTL，定期续期避免中途过期
                // 而被另一轮执行并发选中同一批人；按时间而非逐封访问缓存。
                if (time() - $lastLockRefresh >= self::LOCK_REFRESH_SECONDS) {
                    $this->refreshLock($lock);
                    $lastLockRefresh = time();
                }

                // 时间预算用完就收尾：剩余收件人留给下一个调度槽位，
                // 不把队列任务拖到被 timeout 强杀。
                if (microtime(true) - $runStartedAt >= self::RUN_BUDGET_SECONDS) {
                    $stoppedByBudget = true;

                    break;
                }

                if (! $campaign->shouldStillReceive($user)) {
                    $skipUserIds[$user->id] = true;
                    $pendingLeft = max(0, $pendingLeft - 1);

                    continue;
                }

                // 每封前按最新积压与时刻重算目标间隔：名额充足时把积压
                // 平滑摊到当天剩余时间；积压增长时自动缩短间隔（最低到
                // 硬安全间隔），避免待回归人群持续积压。
                // 先等待再渲染：预算到点时不会白白渲染一封最终不发的邮件，
                // 长间隔期间也不持有渲染结果。
                $wait = $this->pacer->wait($this->pacer->plan($pendingLeft), $lastAttemptAt);

                if ($wait > 0) {
                    // 等待会超出剩余预算：本次先不发这一封，也不记为失败，
                    // 下一个槽位重新计算等待时间。
                    if (microtime(true) - $runStartedAt + $wait >= self::RUN_BUDGET_SECONDS) {
                        $stoppedByBudget = true;

                        break;
                    }

                    // 仅当等待可能把执行锁拖到剩余租期以内时才提前续期；
                    // 常规的零点几秒节奏不再逐封读写缓存锁，顶部每分钟续期
                    // 足以覆盖短间隔与慢速重试。预算上限本身小于锁 TTL，
                    // 续期后等待期间锁不会过期。
                    if (time() - $lastLockRefresh + $wait >= self::LOCK_TTL_SECONDS - 30) {
                        $this->refreshLock($lock);
                        $lastLockRefresh = time();
                    }

                    usleep((int) round($wait * 1_000_000));
                }

                $composeFailed = false;

                try {
                    $payload = $campaign->compose($user);
                } catch (Throwable $e) {
                    // 渲染失败是确定性错误：记为失败但不重试、也不计入 SMTP 投递失败。
                    $this->fail($campaign, $user, $e);
                    $payload = null;
                    $composeFailed = true;
                }

                if ($payload === null) {
                    $result = self::RESULT_FAILED;
                } else {
                    $result = $this->sendWithRetry($campaign, $user, $payload);
                    $lastAttemptAt = microtime(true);
                }

                // 收件人永久失败不代表 SMTP 通道异常：跳过此人即可，不累计
                // 连续失败次数，更不触发针对整个账号的投递冷却。
                if ($result === self::RESULT_PERMANENT) {
                    $failed++;
                    $skipUserIds[$user->id] = true;

                    continue;
                }

                if ($result === self::RESULT_BLOCKED || $result === self::RESULT_FAILED) {
                    $failed++;
                    $skipUserIds[$user->id] = true;

                    if ($result === self::RESULT_BLOCKED) {
                        $guardTripped = true;

                        break;
                    }

                    $consecutiveFailures++;

                    if ($consecutiveFailures >= self::MAX_CONSECUTIVE_FAILURES) {
                        $aborted = true;
                        $abortedByTransport = ! $composeFailed;

                        break;
                    }

                    continue;
                }

                $sent++;
                $batchSent++;
                $pendingLeft = max(0, $pendingLeft - 1);
                $consecutiveFailures = 0;
                // 成功送达意味着 SMTP 通道恢复：清零之前的被锁升级计数。
                $this->guard->recordSuccess();

                // 已送达但入库失败：去重时间戳没有写成，本次运行必须显式
                // 排除此人，否则后续批次会再次选中并重发同一封邮件。
                if ($result === self::RESULT_UNRECORDED) {
                    $skipUserIds[$user->id] = true;
                }
            }

            // 时间预算到点：有序退出，剩余名额由下一个调度槽位继续。
            if ($stoppedByBudget) {
                break;
            }

            // 命中账号级故障（被锁/认证失败/服务商限流/配置错误）：冷却已在
            // 发送时记录，本轮立即收手，不再碰 SMTP，等下个槽位或冷却结束后继续。
            if ($guardTripped) {
                break;
            }

            // 连续失败（SMTP 宕机、模板损坏等系统性故障）：本次运行立即收手，
            // 别把剩下的收件人逐个重试三轮并写成失败日志；下一个调度槽位或
            // 修复后自然继续。投递类连续失败额外进入全局冷却，给对端恢复时间。
            if ($aborted) {
                if ($abortedByTransport) {
                    $until = $this->guard->trip(SmtpGuard::KIND_DELIVERY);
                    $this->logError('[lcoy/retention-mail] '.$campaign->type()->value.' pass aborted after '.self::MAX_CONSECUTIVE_FAILURES.' consecutive failures; SMTP sending paused until '.$until->toDateTimeString().'.', [
                        'sent' => $sent,
                        'failed' => $failed,
                    ]);
                } else {
                    $this->logError('[lcoy/retention-mail] '.$campaign->type()->value.' pass aborted after '.self::MAX_CONSECUTIVE_FAILURES.' consecutive compose failures; check the email template.', [
                        'sent' => $sent,
                        'failed' => $failed,
                    ]);
                }

                break;
            }

            // 配额扣减：执行锁保证本进程是当前唯一写入者，本地按已送达数
            // 递减与重新聚合 send_log 结果一致，省掉每批一次窗口聚合查询；
            // 无锁驱动（NoLock）下可能有并发执行，仍回到数据库重新读取。
            $remaining = $lock instanceof NoLock
                ? $this->rateLimiter->remaining()
                : max(0, $remaining - $batchSent);

            // 取回的候选人少于请求量：资格查询已无其他人可选（被排除的都是
            // 本次失败/跳过的），不必再为空名单跑一轮配额查询。
            if (! $fullBatch) {
                break;
            }
        }

        return ['sent' => $sent, 'failed' => $failed];
    }

    private function sendWithRetry(Campaign $campaign, User $user, MailPayload $payload): string
    {
        for ($attempt = 1; $attempt <= self::SEND_ATTEMPTS; $attempt++) {
            try {
                $this->mailer->send($user, $payload);

                // 邮件已经发出：之后的入库失败绝不能进入重试循环导致重复发信。
                return $this->persistSent($campaign, $user);
            } catch (Throwable $e) {
                // 分类与错误摘要一次遍历完成，后续写日志/发信记录直接复用，
                // 不再重复拼接整条异常链。
                $classified = $this->guard->classifyDetailed($e);
                $kind = $classified['kind'];
                $detail = $classified['detail'];

                // 账号被锁 / 认证失败 / 服务商限流 / 独立 SMTP 配置无效：
                // 继续重试或换下一个收件人只会加深风控或空耗队列。记录一次
                // 失败、触发全局冷却并中止本轮。
                if (SmtpGuard::shouldTrip($kind)) {
                    $this->fail($campaign, $user, $e, $detail);
                    $until = $this->guard->trip($kind);
                    $this->logError('[lcoy/retention-mail] SMTP '.$kind.' failure; sending paused until '.$until->toDateTimeString().'.', [
                        'campaign' => $campaign->type()->value,
                        'user_id' => $user->id,
                        'reason' => $detail,
                    ]);

                    return self::RESULT_BLOCKED;
                }

                // 收件人不存在 / 地址被拒：重试不会改变结果，直接跳过。
                if ($kind === SmtpGuard::KIND_PERMANENT) {
                    $this->fail($campaign, $user, $e, $detail);

                    return self::RESULT_PERMANENT;
                }

                if ($attempt === self::SEND_ATTEMPTS) {
                    $this->fail($campaign, $user, $e, $detail);
                } else {
                    // 指数退避：首次失败等 1 秒、第二次等 2 秒，别对临时故障猛敲。
                    usleep(1_000_000 * (2 ** ($attempt - 1)));
                }
            }
        }

        return self::RESULT_FAILED;
    }

    /**
     * 把「已送达」的两条记录作为同一个事务写入：发送日志（限流与审计的
     * 唯一事实来源）与活动的去重时间戳要么同时生效、要么同时不生效——
     * 只写一半会让下一轮要么重复发信（缺时间戳），要么少计配额（缺日志）。
     *
     * 这里的任何失败都不重发邮件，只记录错误并由调用方在本次运行内跳过。
     */
    private function persistSent(Campaign $campaign, User $user): string
    {
        try {
            $this->db->transaction(function () use ($campaign, $user): void {
                SendLog::record($user->id, $campaign->type(), $user->email, SendLog::STATUS_SENT);
                $campaign->recordSent($user);
            });

            return self::RESULT_DELIVERED;
        } catch (Throwable $e) {
            $this->logError('[lcoy/retention-mail] '.$campaign->type()->value.' delivered but bookkeeping failed; recipient skipped for this pass.', [
                'user_id' => $user->id,
                'reason' => $e->getMessage(),
            ]);

            return self::RESULT_UNRECORDED;
        }
    }

    private function fail(Campaign $campaign, User $user, Throwable $error, ?string $detail = null): void
    {
        // 保存完整异常链：SMTP 返回码常在内层异常里，只写最外层消息会丢失
        // 454/535 等关键响应码，后台排查与状态展示都依赖它。
        // 调用方已完成分类时直接复用摘要；渲染失败等路径没有预生成，这里补算。
        $detail ??= SmtpGuard::describe($error);
        $detail = $detail === '' ? $error::class : $detail;

        try {
            SendLog::record(
                $user->id,
                $campaign->type(),
                $user->email,
                SendLog::STATUS_FAILED,
                $detail
            );
        } catch (Throwable $recordError) {
            // 失败日志写不进去（数据库瞬断等）也不能中断整批发送：
            // 调用方仍会跳过这位收件人并继续处理下一位。
            $this->logError('[lcoy/retention-mail] failed to write send_log row.', [
                'user_id' => $user->id,
                'reason' => $recordError->getMessage(),
            ]);
        }

        // A bad recipient must not stall the batch, but it should be visible
        // outside the send log too.
        $this->logError('[lcoy/retention-mail] '.$campaign->type()->value.' send failed.', [
            'user_id' => $user->id,
            'reason' => $detail,
        ]);
    }

    /**
     * 记录错误日志本身也可能失败（日志目录不可写、磁盘满等）。日志是排查
     * 辅助，绝不能反过来中断发送流程或触发重复发送，因此这里的异常全部吞掉。
     *
     * @param array<string, mixed> $context
     */
    private function logError(string $message, array $context): void
    {
        try {
            $this->logger->error($message, $context);
        } catch (Throwable) {
            // 没有可用的日志出口时保持主流程继续。
        }
    }

    /**
     * 续期执行锁（缓存驱动支持时）。
     */
    private function refreshLock(Lock $lock): void
    {
        if (! $lock instanceof NoLock && method_exists($lock, 'refresh')) {
            $lock->refresh(self::LOCK_TTL_SECONDS);
        }
    }

    private function acquireLock(): ?Lock
    {
        $store = $this->cache->getStore();

        if (! $store instanceof LockProvider) {
            // 无锁支持（自定义缓存驱动）：不阻塞执行。配额仍精确（读发送
            // 日志），只是两个重叠的执行可能选中同一个收件人，最坏情况下
            // 一位用户收到重复邮件。NoLock 自带全部空操作实现。
            return new NoLock(self::LOCK_KEY, 0);
        }

        $lock = $store->lock(self::LOCK_KEY, self::LOCK_TTL_SECONDS);

        return $lock->get() ? $lock : null;
    }
}

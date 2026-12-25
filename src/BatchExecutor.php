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

use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Cache\NoLock;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\ConnectionInterface;
use Lcoy\RetentionMail\Campaign\Campaign;
use Lcoy\RetentionMail\Mail\CampaignMailer;
use Lcoy\RetentionMail\Mail\MailPayload;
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
 * the batch down. Only transport failures are retried, up to three attempts;
 * a recipient that still fails is logged as 'failed' and skipped, and the
 * next pass picks it up again naturally.
 */
class BatchExecutor
{
    private const LOCK_KEY = 'lcoy-retention-mail:executor';
    private const LOCK_TTL_SECONDS = 600;
    private const SEND_ATTEMPTS = 3;
    /** 连续失败达到该数量即中止本次运行，避免 SMTP 宕机时把整份名单扫成失败日志 */
    private const MAX_CONSECUTIVE_FAILURES = 5;

    /** 传输成功且两条入库记录都已提交 */
    private const RESULT_DELIVERED = 'delivered';
    /** 传输成功但入库失败：绝不重发，本次运行内跳过该收件人 */
    private const RESULT_UNRECORDED = 'unrecorded';
    /** 传输重试耗尽，已写入 failed 日志 */
    private const RESULT_FAILED = 'failed';

    public function __construct(
        private readonly RateLimiter $rateLimiter,
        private readonly CampaignMailer $mailer,
        private readonly CacheRepository $cache,
        private readonly SettingsRepositoryInterface $settings,
        private readonly LoggerInterface $logger,
        private readonly ConnectionInterface $db,
    ) {
    }

    /**
     * @return array{sent: int, failed: int}
     */
    public function run(Campaign $campaign): array
    {
        // Quota check first, without the lock: when the windows are spent
        // there is nothing to do, and skipping the lock entirely avoids
        // waking a second pass just to tell it to go away.
        if ($this->rateLimiter->remaining() <= 0) {
            return ['sent' => 0, 'failed' => 0];
        }

        $lock = $this->acquireLock();

        if ($lock === null) {
            return ['sent' => 0, 'failed' => 0];
        }

        try {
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
        // 数字输入框允许小数（例如 0.5 秒的密集发送），按浮点处理。
        $pause = max(0, (float) $this->settings->get('lcoy-retention-mail.rate.seconds_between_batches', 15));
        $batchSize = $this->rateLimiter->batchSize();
        // 配额进入循环只读一次，锁内按实际送达数本地递减（见下方）。
        $remaining = $this->rateLimiter->remaining();
        $consecutiveFailures = 0;
        $aborted = false;

        while ($remaining > 0) {
            $allowed = min($batchSize, $remaining);
            $recipients = $campaign->recipients($allowed, array_keys($skipUserIds));

            if ($recipients->isEmpty()) {
                break;
            }

            $fullBatch = $recipients->count() >= $allowed;
            $batchSent = 0;

            foreach ($recipients as $user) {
                // 每处理一位就续期执行锁：慢速 SMTP 重试下单个批次可能接近
                // 锁的 TTL，锁若在中途过期，另一轮执行会并发选中同一批人。
                $this->refreshLock($lock);

                if (! $campaign->shouldStillReceive($user)) {
                    $skipUserIds[$user->id] = true;

                    continue;
                }

                try {
                    $payload = $campaign->compose($user);
                } catch (Throwable $e) {
                    $this->fail($campaign, $user, $e);
                    $failed++;
                    $skipUserIds[$user->id] = true;
                    $consecutiveFailures++;

                    if ($consecutiveFailures >= self::MAX_CONSECUTIVE_FAILURES) {
                        $aborted = true;

                        break;
                    }

                    continue;
                }

                $result = $this->sendWithRetry($campaign, $user, $payload);

                if ($result === self::RESULT_FAILED) {
                    $failed++;
                    $skipUserIds[$user->id] = true;
                    $consecutiveFailures++;

                    if ($consecutiveFailures >= self::MAX_CONSECUTIVE_FAILURES) {
                        $aborted = true;

                        break;
                    }

                    continue;
                }

                $sent++;
                $batchSent++;
                $consecutiveFailures = 0;

                // 已送达但入库失败：去重时间戳没有写成，本次运行必须显式
                // 排除此人，否则后续批次会再次选中并重发同一封邮件。
                if ($result === self::RESULT_UNRECORDED) {
                    $skipUserIds[$user->id] = true;
                }
            }

            // 连续失败（SMTP 宕机、模板损坏等系统性故障）：本次运行立即收手，
            // 别把剩下的收件人逐个重试三轮并写成失败日志；下一个调度槽位或
            // 修复后自然继续。
            if ($aborted) {
                $this->logError('[lcoy/retention-mail] '.$campaign->type()->value.' pass aborted after '.self::MAX_CONSECUTIVE_FAILURES.' consecutive failures.', [
                    'sent' => $sent,
                    'failed' => $failed,
                ]);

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

            // Sleep only when mail actually went out and the quota still allows
            // more — pacing can never push a pass past any window limit. A batch
            // that delivered nothing (everybody opted out mid-run) goes
            // straight on to the next one instead of burning the pause.
            if ($batchSent > 0 && $pause > 0 && $remaining > 0) {
                $pause >= 1 ? sleep((int) $pause) : usleep((int) round($pause * 1_000_000));
            }
        }

        return ['sent' => $sent, 'failed' => $failed];
    }

    private function sendWithRetry(Campaign $campaign, User $user, MailPayload $payload): string
    {
        $delivered = false;

        for ($attempt = 1; $attempt <= self::SEND_ATTEMPTS; $attempt++) {
            try {
                $this->mailer->send($user, $payload);
                $delivered = true;

                break;
            } catch (Throwable $e) {
                if ($attempt === self::SEND_ATTEMPTS) {
                    $this->fail($campaign, $user, $e);
                } else {
                    // Brief backoff before the retry — one second, enough for a
                    // transport hiccup without eating into the pacing budget.
                    usleep(1000000);
                }
            }
        }

        if (! $delivered) {
            return self::RESULT_FAILED;
        }

        // 邮件已经发出：之后的入库失败绝不能进入重试循环导致重复发信。
        return $this->persistSent($campaign, $user);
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

    private function fail(Campaign $campaign, User $user, Throwable $error): void
    {
        try {
            SendLog::record(
                $user->id,
                $campaign->type(),
                $user->email,
                SendLog::STATUS_FAILED,
                $error->getMessage()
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
            'reason' => $error->getMessage(),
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
        if (method_exists($lock, 'refresh')) {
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
            return new NoLock('lcoy-retention-mail:executor', 0);
        }

        $lock = $store->lock(self::LOCK_KEY, self::LOCK_TTL_SECONDS);

        return $lock->get() ? $lock : null;
    }
}

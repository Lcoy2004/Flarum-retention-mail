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

namespace Lcoy\RetentionMail\Job;

use Flarum\Queue\AbstractJob;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Lcoy\RetentionMail\BatchExecutor;
use Lcoy\RetentionMail\CampaignType;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * One campaign's turn through the rate-limited executor.
 *
 * Only the campaign type and the optional queue marker token are serialized —
 * everything else is resolved when the job runs, so a settings change
 * (threshold, template, quota) made between enqueueing and running is picked
 * up, never queued stale.
 */
class ProcessCampaign extends AbstractJob
{
    /**
     * The default queue worker timeout is 60 seconds, but a paced pass
     * (batch size x pause between batches) can legitimately run longer than
     * that before the quota is spent. The timeout and the extra attempt are
     * both safe here: progress is written per recipient the moment it
     * happens (send log + dedup timestamp), so a killed and retried job
     * simply continues with whoever is still due.
     */
    public int $timeout = 900;
    public int $tries = 2;
    /** 失败/超时后的重试延迟（秒）：避免立即重跑在锁刚释放的瞬间再次抢占 */
    public int $backoff = 60;

    /** 排队标记持有者令牌；保留默认值以兼容升级前已入队、未携带该字段的旧任务 */
    private ?string $queueToken = null;

    public function __construct(
        private readonly CampaignType $campaign,
        ?string $queueToken = null,
    ) {
        $this->queueToken = $queueToken;
        parent::__construct();
    }

    public function handle(Container $container): void
    {
        $markers = $container->make(CampaignQueueMarker::class);

        // 同一活动已有带标记的任务在排队/执行时，跳过误入队的重复任务。
        if (! $markers->owns($this->campaign, $this->queueToken)) {
            return;
        }

        try {
            // 跨进程的设置缓存（例如 fof/redis 把全量设置放进 Redis，TTL 一小时）
            // 必须先清：worker 是长驻进程，管理员刚保存的阈值、模板与配额若还
            // 留在旧快照里，本次任务会用过期配置发送——对限流参数尤其危险。
            // 该键只是设置表的一份快照（本表仅数百行），重建成本可以忽略。
            if ($container->bound('cache.settings')) {
                $container->make('cache.settings')->forget('flarum:settings');
            }

            // Flarum's settings repository memoises every setting for the life
            // of the process. Queue workers are long-lived, so without dropping
            // the singleton an admin's change (threshold, template, quota) would
            // only take effect after a worker restart; re-resolving reads the
            // current values from the database for this job.
            if ($container instanceof IlluminateContainer) {
                $container->forgetInstance(SettingsRepositoryInterface::class);
            }

            $startedAt = microtime(true);
            $executor = $container->make(BatchExecutor::class);
            $totals = $executor->run($container->make($this->campaign->campaignClass()));

            // 每轮产出写入应用日志，便于在 worker 日志里核对发送量、失败量与耗时；
            // 日志写不进去也不能把已完成的发送变成失败任务。
            if ($totals['sent'] > 0 || $totals['failed'] > 0) {
                try {
                    /** @var LoggerInterface $logger */
                    $logger = $container->make(LoggerInterface::class);
                    $logger->info('[lcoy/retention-mail] campaign pass finished.', [
                        'campaign' => $this->campaign->value,
                        'sent' => $totals['sent'],
                        'failed' => $totals['failed'],
                        'duration_seconds' => round(microtime(true) - $startedAt, 1),
                    ]);
                } catch (Throwable) {
                    // 忽略：日志失败不影响任务结果。
                }
            }
        } finally {
            $markers->release($this->campaign, $this->queueToken);
        }
    }
}

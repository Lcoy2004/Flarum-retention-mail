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

/**
 * One campaign's turn through the rate-limited executor.
 *
 * Only the campaign type is serialized — everything else is resolved when
 * the job runs, so a settings change (threshold, template, quota) made
 * between enqueueing and running is picked up, never queued stale.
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

    public function __construct(
        private readonly CampaignType $campaign,
    ) {
        parent::__construct();
    }

    public function handle(Container $container): void
    {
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

        $executor = $container->make(BatchExecutor::class);

        $executor->run($container->make($this->campaign->campaignClass()));
    }
}

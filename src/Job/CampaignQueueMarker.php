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

use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Lcoy\RetentionMail\CampaignType;
use Throwable;

/**
 * 活动级队列去重标记。
 *
 * 调度槽位每 5 分钟触发一次，而单轮发送最长运行 540 秒：没有标记时，
 * 长轮次尚未结束的后续槽位会继续把同一活动推入队列，积压任务在 worker
 * 结束后又会背靠背启动。这里把标记的申请、持有校验与释放收拢到一处，
 * 让调度命令与队列任务都只关心"有没有占到位"，不再各自操作缓存细节。
 */
final class CampaignQueueMarker
{
    /** 标记 TTL（秒）：覆盖最坏串行排队 + 单轮运行时间，进程异常退出后自动过期 */
    public const TTL_SECONDS = 1800;

    public function __construct(
        private readonly CacheRepository $cache,
    ) {
    }

    public static function key(CampaignType $campaign): string
    {
        return 'lcoy-retention-mail:queued:'.$campaign->value;
    }

    /**
     * 申请排队标记；返回非空令牌表示归当前入队者所有，null 表示已有任务。
     * 缓存暂不可用时仍返回令牌放行入队，由执行锁与发送节奏兜底。
     */
    public function reserve(CampaignType $campaign): ?string
    {
        $token = bin2hex(random_bytes(8));

        try {
            return $this->cache->add(self::key($campaign), $token, self::TTL_SECONDS) ? $token : null;
        } catch (Throwable) {
            return $token;
        }
    }

    /**
     * 当前任务是否仍可执行。标记不存在（未携带标记的旧任务、手动任务或
     * 缓存不可用）时放行；标记属于其他任务时跳过，避免重复执行。
     */
    public function owns(CampaignType $campaign, ?string $token): bool
    {
        try {
            $current = $this->cache->get(self::key($campaign));
        } catch (Throwable) {
            return true;
        }

        if (! is_string($current) || $current === '') {
            return true;
        }

        return $token !== null && $current === $token;
    }

    /**
     * 仅释放当前任务自己的标记，避免旧任务的 finally 误删下一次调度
     * 刚创建的新标记；缓存异常时等 TTL 自动过期，不影响发送结果。
     */
    public function release(CampaignType $campaign, ?string $token): void
    {
        if ($token === null) {
            return;
        }

        try {
            $key = self::key($campaign);

            if ($this->cache->get($key) === $token) {
                $this->cache->forget($key);
            }
        } catch (Throwable) {
            // 缓存暂时不可用时等 TTL 自动过期。
        }
    }
}

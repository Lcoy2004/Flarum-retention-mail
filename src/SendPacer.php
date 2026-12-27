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

use Carbon\Carbon;

/**
 * 24 小时平滑发信节奏规划器。
 *
 * 限额分两层：
 *  - 硬约束：滚动分钟/小时/日窗口上限与批间暂停，折算成「硬安全间隔」。
 *    任何情况下都不会发送得比它更快，保证不触碰每分钟/每小时/每日限额。
 *  - 自适应分配：把当前所有到期待发人数（全局积压）平摊到当天剩余时间，
 *    得到理想单封间隔。临近午夜至少按 1 小时摊，避免为了赶零点而突发；
 *    有积压时间隔最长 5 分钟，避免小队列长时间停滞。
 *
 * 这个设计有两个好性质：
 *  - 没有新收件人加入时，按计划发出的邮件会让「剩余积压 ÷ 剩余时间」保持
 *    不变，也就是全天匀速发送、恰好平滑铺满剩余时段，而不是前快后慢；
 *  - 新收件人持续加入会推高积压、自动缩短间隔（最低到硬安全间隔），
 *    因此吞吐会随待回归人数上升，不会因为节奏保守而越积越多；若积压超过
 *    配额上限，则自动贴着硬安全间隔满速消化，剩余部分顺延到后续时段。
 */
final class SendPacer
{
    /** 临近午夜时的最小规划窗口（秒）：不要把积压压进最后几分钟 */
    private const MIN_HORIZON_SECONDS = 3600;
    /** 有积压时的最长单封间隔（秒）：小队列也能持续推进 */
    private const MAX_IDLE_INTERVAL_SECONDS = 300.0;
    /** 抖动幅度（±15%）：围绕目标间隔浮动，且始终不低于硬安全间隔 */
    private const JITTER_PERCENT = 15;

    public function __construct(
        private readonly RateLimiter $rateLimiter,
    ) {
    }

    /**
     * 所有已启用限额折算出的绝对安全间隔（秒）。
     */
    public function hardInterval(): float
    {
        $interval = $this->rateLimiter->baseInterval();

        foreach ($this->rateLimiter->windows() as $seconds => $limit) {
            $interval = max($interval, $seconds / $limit);
        }

        return $interval;
    }

    /**
     * 根据当前全局积压与时刻计算单封邮件的目标间隔。
     *
     * @return array{interval: float, hard: float}
     */
    public function plan(int $pending, ?Carbon $now = null): array
    {
        $hard = $this->hardInterval();

        if ($pending <= 0) {
            return ['interval' => $hard, 'hard' => $hard];
        }

        $now ??= Carbon::now();
        $secondsLeft = max(0, $now->copy()->startOfDay()->addDay()->getTimestamp() - $now->getTimestamp());
        $horizon = max(self::MIN_HORIZON_SECONDS, $secondsLeft);
        $desired = $horizon / $pending;
        $ceiling = max($hard, self::MAX_IDLE_INTERVAL_SECONDS);

        return [
            'interval' => max($hard, min($desired, $ceiling)),
            'hard' => $hard,
        ];
    }

    /**
     * 距离下一封可发送还需等待的秒数（含随机抖动，且不低于硬安全间隔）。
     *
     * @param array{interval: float, hard: float} $plan
     */
    public function wait(array $plan, ?float $lastAttemptAt, ?float $now = null): float
    {
        if ($plan['interval'] <= 0) {
            return 0.0;
        }

        $jitter = 1.0 + random_int(-self::JITTER_PERCENT, self::JITTER_PERCENT) / 100;
        $gap = max($plan['hard'], $plan['interval'] * $jitter);

        if ($lastAttemptAt === null) {
            return 0.0;
        }

        $now ??= microtime(true);

        return max(0.0, $gap - ($now - $lastAttemptAt));
    }
}

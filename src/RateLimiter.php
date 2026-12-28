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
use Flarum\Settings\SettingsRepositoryInterface;
use Lcoy\RetentionMail\Model\SendLog;
use Throwable;

/**
 * 全局发送配额与硬性限额，从发送日志实时计算。
 *
 * 两个活动共用同一组窗口：统计任意滚动 60/3600/86400 秒内的 'sent' 行数，
 * 因此限制对任意滑动分钟都成立，同一分钟内两个活动同时触发也不会一起超限。
 * 设为 0 表示禁用该窗口。所有已启用窗口合并为一条聚合查询，避免逐窗口
 * 往返数据库。
 *
 * 本类只回答「现在还能发多少」和「哪些窗口启用、折算出的硬安全间隔是
 * 多少」；具体如何把积压平滑分配到全天由 SendPacer 根据待发人数与时间
 * 计算，避免把配额集中打爆，也避免节奏过慢导致人群积压。
 */
class RateLimiter
{
    private const PREFIX = 'lcoy-retention-mail.rate.';

    /** @var array<string, int> 设置键 => 窗口秒数 */
    private const WINDOWS = [
        'max_per_minute' => 60,
        'max_per_hour' => 3600,
        'max_per_day' => 86400,
    ];

    /**
     * 读取不到设置时使用的兜底上限。不能依赖"上游默认值一定存在"：
     * 一旦整条读取链（扩展默认值 → Redis 快照 → 数据库）里任何一环缺值，
     * limit() 拿到 0 就会被 remaining() 理解为"不限"，从而在一分钟内把
     * 整个收件人库发完。这里给出与后台默认一致的显式兜底。
     *
     * @var array<string, int>
     */
    private const FALLBACK_LIMITS = [
        'max_per_minute' => 60,
        'max_per_hour' => 0,
        'max_per_day' => 500,
    ];

    public function __construct(
        private readonly SettingsRepositoryInterface $settings,
    ) {
    }

    /**
     * 当前全局还能发多少封。
     */
    public function remaining(): int
    {
        /** @var array<int, int> 窗口秒数 => 上限 */
        $windows = $this->windows();

        if ($windows === []) {
            return PHP_INT_MAX;
        }

        $now = Carbon::now();
        $maxSeconds = max(array_keys($windows));

        // 三个窗口的聚合写成固定 SQL（literal）：多算的两个 CASE 在同一行
        // 扫描上几乎没有成本，而禁用窗口的列反正没人读；换来的是绑定参数
        // 与列名的完全静态，不引入任何随设置变化的 SQL 片段。
        // DATETIME 按秒存储：窗口多留一秒余量，边界行不会提前滑出而让短
        // 窗口超限；放宽窗口只会让上限更严，绝不会更松。
        $row = SendLog::query()
            ->where('status', SendLog::STATUS_SENT)
            ->where('sent_at', '>=', $now->copy()->subSeconds($maxSeconds + 1))
            ->selectRaw(
                'SUM(CASE WHEN sent_at >= ? THEN 1 ELSE 0 END) AS window_60'
                .', SUM(CASE WHEN sent_at >= ? THEN 1 ELSE 0 END) AS window_3600'
                .', SUM(CASE WHEN sent_at >= ? THEN 1 ELSE 0 END) AS window_86400',
                [
                    $now->copy()->subSeconds(61)->toDateTimeString(),
                    $now->copy()->subSeconds(3601)->toDateTimeString(),
                    $now->copy()->subSeconds(86401)->toDateTimeString(),
                ]
            )
            ->toBase()
            ->first();

        $remaining = PHP_INT_MAX;

        foreach ($windows as $seconds => $limit) {
            $count = (int) ($row->{'window_'.$seconds} ?? 0);
            $remaining = min($remaining, max(0, $limit - $count));
        }

        return $remaining;
    }

    /**
     * 管理员配置的批次大小（不受配额约束）。
     */
    public function batchSize(): int
    {
        return max(1, (int) $this->settings->get(self::PREFIX.'batch_size', 20));
    }

    /**
     * 由「批间暂停 ÷ 每批数量」折算的基础单封间隔（秒）。
     */
    public function baseInterval(): float
    {
        $pause = max(0.0, (float) $this->settings->get(self::PREFIX.'seconds_between_batches', 15));

        return $pause > 0 ? $pause / $this->batchSize() : 0.0;
    }

    /**
     * 最近一封成功邮件的发送时间，用于跨触发/跨队列任务延续发送间隔。
     *
     * 排空循环中途退出后，下一个槽位如果恰好紧接着启动（例如队列里还有
     * 积压任务），靠这个时间判断还差多久才到下一封，而不是立刻连发两封。
     */
    public function lastSentAt(): ?Carbon
    {
        $value = SendLog::query()
            ->where('status', SendLog::STATUS_SENT)
            ->orderByDesc('sent_at')
            ->toBase()
            ->value('sent_at');

        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * 后台展示用的本地窗口上限（分钟/小时/每天），0 表示该窗口不限。
     *
     * @return array{minute: int, hour: int, day: int}
     */
    public function limits(): array
    {
        return [
            'minute' => $this->limit('max_per_minute'),
            'hour' => $this->limit('max_per_hour'),
            'day' => $this->limit('max_per_day'),
        ];
    }

    /**
     * 已启用的限额窗口：窗口秒数 => 上限。0 表示不限，不参与配额与节奏计算。
     *
     * @return array<int, int>
     */
    public function windows(): array
    {
        $windows = [];

        foreach (self::WINDOWS as $key => $seconds) {
            $limit = $this->limit($key);

            if ($limit > 0) {
                $windows[$seconds] = $limit;
            }
        }

        return $windows;
    }

    private function limit(string $key): int
    {
        return max(0, (int) $this->settings->get(
            self::PREFIX.$key,
            self::FALLBACK_LIMITS[$key] ?? 0
        ));
    }
}

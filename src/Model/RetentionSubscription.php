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

namespace Lcoy\RetentionMail\Model;

use Carbon\Carbon;
use Flarum\Database\AbstractModel;
use Lcoy\RetentionMail\CampaignType;

/**
 * 用户订阅状态伴随表。
 *
 * 所有写入均通过本类的 upsert 辅助方法完成——发送流程与退订流程可能同时
 * 首次创建同一用户的行，upsert 天然安全，而读改写不安全。
 *
 * 语义：
 * - digest_enabled NULL = 跟随 digest.default_opt_in 设置；1/0 = 用户明确选择；
 * - inactive_reminder_opted_out 1 = 不再接收召回邮件；
 * - unsubscribed_at 记录最近一次通过邮件链接退订的时间（审计用）；
 * - last_*_at 为各活动的去重时间戳。
 *
 * @property int $id
 * @property int $user_id
 * @property bool|null $digest_enabled
 * @property bool $inactive_reminder_opted_out
 * @property Carbon|null $unsubscribed_at
 * @property Carbon|null $last_digest_sent_at
 * @property Carbon|null $last_inactive_reminder_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class RetentionSubscription extends AbstractModel
{
    public const TABLE = 'lcoy_retention_mail_subscriptions';

    protected $table = self::TABLE;

    protected $casts = [
        'user_id' => 'int',
        'digest_enabled' => 'bool',
        'inactive_reminder_opted_out' => 'bool',
        'unsubscribed_at' => 'datetime',
        'last_digest_sent_at' => 'datetime',
        'last_inactive_reminder_at' => 'datetime',
    ];

    public $timestamps = true;

    /**
     * 读取用户的订阅行（若存在）。
     */
    public static function for(int $userId): ?static
    {
        return static::query()->where('user_id', $userId)->first();
    }

    /**
     * 该用户是否已退订某类邮件：只取对应列，供高频访问的退订确认页
     * 做状态判断，避免整行水合。
     */
    public static function hasUnsubscribed(int $userId, CampaignType $campaign): bool
    {
        if ($campaign === CampaignType::Digest) {
            $value = static::query()->where('user_id', $userId)->value('digest_enabled');

            return $value !== null && ! (bool) $value;
        }

        $value = static::query()->where('user_id', $userId)->value('inactive_reminder_opted_out');

        return (bool) $value;
    }

    /**
     * 只取周报开关列：无行或 NULL（未选择）都返回 NULL。用户序列化路径
     * （每个页面加载一次）用它避免整行水合。
     */
    public static function digestEnabledFor(int $userId): ?bool
    {
        $value = static::query()->where('user_id', $userId)->value('digest_enabled');

        return $value === null ? null : (bool) $value;
    }

    /**
     * 保存用户的周报开关选择。重新订阅同时清除邮件链接退订的标记，
     * 退订则只关闭周报——全局退订只保留给邮件链接触发。
     */
    public static function setDigestEnabled(int $userId, bool $enabled): void
    {
        self::upsertRow($userId, [
            'digest_enabled' => $enabled,
            'unsubscribed_at' => null,
        ], $enabled
            ? ['digest_enabled', 'unsubscribed_at', 'updated_at']
            : ['digest_enabled', 'updated_at']);
    }

    /**
     * 后台手动取消/恢复召回邮件。取消即写入 opted_out，恢复即清除它——
     * 两者都由资格查询直接消费，下一次运行立即生效。
     */
    public static function setInactiveOptOut(int $userId, bool $optedOut): void
    {
        self::upsertRow($userId, [
            'inactive_reminder_opted_out' => $optedOut,
        ], ['inactive_reminder_opted_out', 'updated_at']);
    }

    /**
     * 记录一次周报发送（去重时间戳立即写入，不批量延迟）。
     */
    public static function markDigestSent(int $userId, Carbon $now): void
    {
        self::upsertRow($userId, [
            'last_digest_sent_at' => $now,
        ], ['last_digest_sent_at', 'updated_at'], $now);
    }

    /**
     * 记录一次召回发送（插入时显式置 false，更新时只动时间戳）。
     */
    public static function markInactiveReminderSent(int $userId, Carbon $now): void
    {
        self::upsertRow($userId, [
            'inactive_reminder_opted_out' => false,
            'last_inactive_reminder_at' => $now,
        ], ['last_inactive_reminder_at', 'updated_at'], $now);
    }

    /**
     * 通过邮件链接退订某一类邮件。两类邮件各自独立抑制。
     */
    public static function recordUnsubscribe(int $userId, CampaignType $campaign, Carbon $now): void
    {
        if ($campaign === CampaignType::Digest) {
            self::upsertRow($userId, [
                'digest_enabled' => false,
                'unsubscribed_at' => $now,
            ], ['digest_enabled', 'unsubscribed_at', 'updated_at'], $now);

            return;
        }

        self::upsertRow($userId, [
            'inactive_reminder_opted_out' => true,
            'unsubscribed_at' => $now,
        ], ['inactive_reminder_opted_out', 'unsubscribed_at', 'updated_at'], $now);
    }

    /**
     * 单行 upsert：user_id 冲突时只更新指定列，created_at 仅插入时写入。
     *
     * @param array<string, mixed> $values
     * @param string[] $updateColumns
     */
    private static function upsertRow(int $userId, array $values, array $updateColumns, ?Carbon $now = null): void
    {
        $now ??= Carbon::now();

        (new static())->getConnection()->table(static::TABLE)->upsert(
            array_merge([
                'user_id' => $userId,
                'created_at' => $now,
                'updated_at' => $now,
            ], $values),
            ['user_id'],
            $updateColumns
        );
    }
}

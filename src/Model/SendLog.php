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
 * 发送日志：每次发送尝试写一行（成功或失败），限流器按 sent 行计数。
 *
 * @property int $id
 * @property int $user_id
 * @property CampaignType $campaign_type
 * @property string $email
 * @property string $status 'sent' | 'failed'
 * @property string|null $error_message
 * @property Carbon $sent_at
 */
class SendLog extends AbstractModel
{
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';

    public const TABLE = 'lcoy_retention_mail_send_log';

    protected $table = self::TABLE;

    protected $casts = [
        'user_id' => 'int',
        'campaign_type' => CampaignType::class,
        'sent_at' => 'datetime',
    ];

    /** 与表结构对齐的写入上限：超长值在 MySQL 严格模式下会直接抛错，导致整条发送记录丢失。 */
    private const MAX_EMAIL_LENGTH = 190;
    private const MAX_ERROR_LENGTH = 2000;

    public $timestamps = false;

    /**
     * 每次尝试立即落库（成功或失败），保证限流计数与崩溃进度都精确。
     */
    public static function record(
        int $userId,
        CampaignType $campaign,
        string $email,
        string $status,
        ?string $error = null,
    ): static {
        $log = new static();

        $log->user_id = $userId;
        $log->campaign_type = $campaign;
        // users.email 允许 255 字符，而日志列为 190：按字符截断而不是让
        // 数据库报 "Data too long" 把一次真实发送记录整行丢掉。
        $log->email = mb_substr($email, 0, self::MAX_EMAIL_LENGTH, 'UTF-8');
        $log->status = $status;
        // 传输层报错文本可能带整段 SMTP 响应，截断到远小于 TEXT 上限。
        $log->error_message = $error === null
            ? null
            : mb_substr($error, 0, self::MAX_ERROR_LENGTH, 'UTF-8');
        $log->sent_at = Carbon::now();

        $log->save();

        return $log;
    }

    /**
     * 最近一次指定状态的发送记录，供后台状态面板展示最近成功/失败。
     */
    public static function latestByStatus(string $status): ?static
    {
        return static::query()
            ->where('status', $status)
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->first();
    }
}

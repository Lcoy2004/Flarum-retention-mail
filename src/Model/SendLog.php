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
        $log->email = $email;
        $log->status = $status;
        $log->error_message = $error;
        $log->sent_at = Carbon::now();

        $log->save();

        return $log;
    }
}

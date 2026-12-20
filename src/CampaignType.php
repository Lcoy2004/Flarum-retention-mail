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

use Lcoy\RetentionMail\Campaign\Campaign;
use Lcoy\RetentionMail\Campaign\DigestCampaign;
use Lcoy\RetentionMail\Campaign\InactiveCampaign;

/**
 * 本扩展发送的两类自动邮件。
 *
 * 使用字符串枚举（而非类常量）：值会写入 send_log.campaign_type、
 * 序列进队列任务（ProcessCampaign），并作为 --campaign 选项的取值。
 */
enum CampaignType: string
{
    case Inactive = 'inactive';
    case Digest = 'digest';

    /**
     * 解析 --campaign 选项；null 表示未指定。
     */
    public static function fromOption(?string $value): ?self
    {
        return $value === null || $value === '' ? null : self::tryFrom($value);
    }

    /**
     * 该活动对应的实现类（容器解析，构造依赖自动注入）。
     *
     * @return class-string<Campaign>
     */
    public function campaignClass(): string
    {
        return match ($this) {
            self::Inactive => InactiveCampaign::class,
            self::Digest => DigestCampaign::class,
        };
    }
}

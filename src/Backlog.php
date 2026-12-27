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

use Lcoy\RetentionMail\Campaign\DigestCampaign;
use Lcoy\RetentionMail\Campaign\InactiveCampaign;

/**
 * 全局待发积压统计：两个启用的活动共用同一组发送配额，规划节奏时必须按
 * 合计待发人数计算。若各自只看自己的小队列，会低估整体压力、把共享配额
 * 晾在一边，导致周报或召回邮件排队越来越久。
 */
final class Backlog
{
    public function __construct(
        private readonly InactiveCampaign $inactive,
        private readonly DigestCampaign $digest,
    ) {
    }

    /**
     * 各已启用活动的待发人数；未启用的活动不参与统计，记为 0。
     *
     * @return array{inactive: int, digest: int}
     */
    public function counts(): array
    {
        return [
            'inactive' => $this->inactive->isEnabled() ? $this->inactive->pendingCount() : 0,
            'digest' => $this->digest->isEnabled() ? $this->digest->pendingCount() : 0,
        ];
    }

    /**
     * 当前全部到期收件人的合计数量（发送队列的真实积压量）。
     */
    public function pendingCount(): int
    {
        return (int) array_sum($this->counts());
    }
}

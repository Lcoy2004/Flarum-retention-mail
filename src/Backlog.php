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
     * 各活动的启用状态与待发人数；停用的活动不参与统计，待发数记为 0。
     * 后台状态面板与节奏规划共用同一次解析，避免重复读取启停设置。
     *
     * @return array{inactive: array{enabled: bool, pending: int}, digest: array{enabled: bool, pending: int}}
     */
    public function states(): array
    {
        $inactiveEnabled = $this->inactive->isEnabled();
        $digestEnabled = $this->digest->isEnabled();

        return [
            'inactive' => [
                'enabled' => $inactiveEnabled,
                'pending' => $inactiveEnabled ? $this->inactive->pendingCount() : 0,
            ],
            'digest' => [
                'enabled' => $digestEnabled,
                'pending' => $digestEnabled ? $this->digest->pendingCount() : 0,
            ],
        ];
    }

    /**
     * 当前全部到期收件人的合计数量（发送队列的真实积压量）：直接统计
     * 各已启用活动，未启用的记为 0，不再经由中间数组汇总。
     */
    public function pendingCount(): int
    {
        return ($this->inactive->isEnabled() ? $this->inactive->pendingCount() : 0)
            + ($this->digest->isEnabled() ? $this->digest->pendingCount() : 0);
    }
}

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

namespace Lcoy\RetentionMail\Admin;

use Flarum\Http\RequestUtil;
use Lcoy\RetentionMail\Backlog;
use Lcoy\RetentionMail\CampaignType;
use Lcoy\RetentionMail\Digest\DigestAnchor;
use Lcoy\RetentionMail\Mail\SmtpGuard;
use Lcoy\RetentionMail\Model\SendLog;
use Lcoy\RetentionMail\RateLimiter;
use Lcoy\RetentionMail\SendPacer;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * 后台「运行状态」：一次请求汇总扩展的整体状态。
 *
 * 状态优先级：两个活动都停用 → stopped；有活动启用且 SMTP 处于保护冷却 →
 * cooldown；启用中但当前配额已用尽 → limited；其余为 normal。判定统一放在
 * 这里，前端只负责展示，避免面板与调度命令各自解释状态。
 */
class StatusController implements RequestHandlerInterface
{
    public function __construct(
        private readonly RateLimiter $rateLimiter,
        private readonly SendPacer $pacer,
        private readonly Backlog $backlog,
        private readonly SmtpGuard $guard,
        private readonly DigestAnchor $anchor,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        RequestUtil::getActor($request)->assertAdmin();

        $campaigns = [];
        $enabledCount = 0;
        $totalPending = 0;
        $states = $this->backlog->states();

        foreach (CampaignType::cases() as $type) {
            $state = $states[$type->value];
            $pendingCount = $state['pending'];
            $enabledCount += $state['enabled'] ? 1 : 0;
            $totalPending += $pendingCount;

            $row = [
                'enabled' => $state['enabled'],
                'pending' => $pendingCount > 0,
                'pendingCount' => $pendingCount,
            ];

            if ($type === CampaignType::Digest) {
                // 下一个周切点：管理员关心的"下一次按计划什么时候发"。
                $row['nextSendPoint'] = $this->anchor->nextSendPoint()->format('Y-m-d H:i');
            }

            $campaigns[$type->value] = $row;
        }

        $guard = $this->guard->status();
        $remaining = $this->rateLimiter->remaining();
        $remaining = $remaining === PHP_INT_MAX ? null : $remaining;
        $interval = $totalPending > 0 ? (int) round($this->pacer->plan($totalPending)['interval']) : null;

        // 最近发送结果直接来自 send_log：成功与失败分开展示，避免把
        // “没有生效中的冷却”误解成“SMTP 一定没有被限额”。
        $lastSuccessAt = $this->rateLimiter->lastSentAt();
        $lastFailure = SendLog::latestByStatus(SendLog::STATUS_FAILED);
        $lastFailureError = $lastFailure?->error_message;
        $lastFailureError = is_string($lastFailureError) ? trim($lastFailureError) : '';

        if (mb_strlen($lastFailureError) > 500) {
            $lastFailureError = mb_substr($lastFailureError, 0, 500).'…';
        }

        if ($enabledCount === 0) {
            $state = 'stopped';
        } elseif ($guard['active']) {
            $state = 'cooldown';
        } elseif ($remaining === 0) {
            $state = 'limited';
        } else {
            $state = 'normal';
        }

        return Json::respond([
            'state' => $state,
            'guard' => [
                'active' => $guard['active'],
                'reason' => $guard['reason'],
                'until' => $guard['until']?->format('Y-m-d H:i:s'),
                'trips' => $guard['trips'],
                'lastSuccessAt' => $lastSuccessAt?->format('Y-m-d H:i:s'),
                'lastFailureAt' => $lastFailure?->sent_at?->format('Y-m-d H:i:s'),
                'lastFailure' => $lastFailureError === '' ? null : $lastFailureError,
            ],
            'campaigns' => $campaigns,
            'rate' => [
                'remaining' => $remaining,
                'pending' => $totalPending,
                'intervalSeconds' => $interval,
            ],
        ]);
    }
}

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
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use Lcoy\RetentionMail\Campaign\Campaign;
use Lcoy\RetentionMail\Campaign\DigestCampaign;
use Lcoy\RetentionMail\Campaign\InactiveCampaign;
use Lcoy\RetentionMail\Digest\DigestAnchor;
use Lcoy\RetentionMail\Model\RetentionSubscription;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * 后台「预计推送人群」：两个活动当前各自有多少到期收件人、按页翻看名单，
 * 以及已被手动取消接收的名单（可从这里恢复）。
 *
 * 名单直接来自活动自身的资格查询，因此和真正发送时选中的是同一批人——
 * 这不是估算，是下一次运行将会命中的集合。两个活动各自独立分页：
 * 名单可能上千人，一次只取一页，不随总人数增长。
 */
class AudienceController implements RequestHandlerInterface
{
    private const PER_PAGE = 10;
    private const SUPPRESSED_LIMIT = 50;

    public function __construct(
        private readonly InactiveCampaign $inactive,
        private readonly DigestCampaign $digest,
        private readonly DigestAnchor $anchor,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        RequestUtil::getActor($request)->assertAdmin();

        $params = $request->getQueryParams();

        return Json::respond([
            'inactive' => $this->campaignReport(
                $this->inactive,
                $this->pageParam($params, 'inactivePage')
            ),
            'digest' => $this->campaignReport(
                $this->digest,
                $this->pageParam($params, 'digestPage')
            ) + [
                // 下一个周切点：管理员关心的"下一次按计划什么时候发"。
                'nextSendPoint' => $this->anchor->nextSendPoint()->format('Y-m-d H:i'),
            ],
            'suppressed' => $this->suppressed(),
        ]);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function pageParam(array $params, string $key): int
    {
        return max(1, (int) ($params[$key] ?? 1));
    }

    /**
     * @return array{enabled: bool, total: int, page: int, pageCount: int, users: array<int, array<string, mixed>>}
     */
    private function campaignReport(Campaign $campaign, int $page): array
    {
        $audience = $campaign->audience(self::PER_PAGE, $page);

        return [
            // 前端徽章只需要启停状态；"是否会有发送"由 enabled + total 即可推断。
            'enabled' => $campaign->isEnabled(),
            'total' => $audience['total'],
            'page' => $audience['page'],
            'pageCount' => $audience['pageCount'],
            'users' => $audience['users']->map(static function (User $user): array {
                $joinedAt = $user->getAttribute('joined_at');
                $lastSeenAt = $user->getAttribute('last_seen_at');

                return [
                    'userId' => (int) $user->id,
                    'username' => (string) ($user->display_name ?: $user->username),
                    'email' => (string) $user->email,
                    'joinedAt' => $joinedAt instanceof \DateTimeInterface ? $joinedAt->format('Y-m-d') : null,
                    'lastSeenAt' => $lastSeenAt instanceof \DateTimeInterface ? $lastSeenAt->format('Y-m-d H:i') : null,
                ];
                // values()：Eloquent 集合的键是模型主键，转数组前必须重排为
                // 连续下标，否则 JSON 数组会变成带键的对象。
            })->values()->all(),
        ];
    }

    /**
     * 当前被抑制的收件人：任一类邮件被取消即出现在此，带各自的取消范围，
     * 管理员据此决定恢复哪一类。
     *
     * @return array<int, array<string, mixed>>
     */
    private function suppressed(): array
    {
        $rows = RetentionSubscription::query()
            ->join('users', 'users.id', '=', RetentionSubscription::TABLE.'.user_id')
            ->where(function (Builder $query): void {
                $query
                    ->where(RetentionSubscription::TABLE.'.inactive_reminder_opted_out', true)
                    // NULL 表示"跟随默认"，不算取消；只有明确关闭才算。
                    ->orWhere(RetentionSubscription::TABLE.'.digest_enabled', false);
            })
            ->orderByDesc(RetentionSubscription::TABLE.'.updated_at')
            ->limit(self::SUPPRESSED_LIMIT)
            ->get([
                RetentionSubscription::TABLE.'.user_id',
                RetentionSubscription::TABLE.'.inactive_reminder_opted_out',
                RetentionSubscription::TABLE.'.digest_enabled',
                'users.username',
                'users.email',
            ]);

        return $rows->map(static function (RetentionSubscription $row): array {
            return [
                'userId' => (int) $row->user_id,
                'username' => (string) ($row->getAttribute('username') ?: ''),
                'email' => (string) $row->getAttribute('email'),
                'inactiveOptOut' => (bool) $row->inactive_reminder_opted_out,
                'digestDisabled' => $row->digest_enabled === false,
            ];
        })->values()->all();
    }
}

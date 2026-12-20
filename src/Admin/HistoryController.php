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
use Illuminate\Database\Eloquent\Builder;
use Laminas\Diactoros\Response;
use Lcoy\RetentionMail\CampaignType;
use Lcoy\RetentionMail\Model\SendLog;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * 后台「发送历史」：send_log 的分页视图。
 *
 * 只读，且只对管理员开放。筛选值一律做白名单校验——未知值当作"不筛选"
 * 而不是拼进 SQL，避免把后台的查询参数当成可信输入。
 */
class HistoryController implements RequestHandlerInterface
{
    private const PER_PAGE = 20;

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        RequestUtil::getActor($request)->assertAdmin();

        $params = $request->getQueryParams();
        $page = max(1, (int) ($params['page'] ?? 1));

        $campaign = null;

        if (isset($params['campaign']) && is_string($params['campaign'])) {
            $campaign = CampaignType::tryFrom($params['campaign'])?->value;
        }

        $status = null;

        if (isset($params['status']) && is_string($params['status'])) {
            $status = in_array($params['status'], [SendLog::STATUS_SENT, SendLog::STATUS_FAILED], true)
                ? $params['status']
                : null;
        }

        // 计数不需要 users 联表（没有针对联表列的过滤条件），去掉后大表
        // 上省一次逐行 join；联表只为取展示用的昵称，见 rowsQuery()。
        $total = $this->filtered(SendLog::query(), $campaign, $status)->count();
        $pageCount = max(1, (int) ceil($total / self::PER_PAGE));

        // 页码越界（手工改 URL，或翻页期间记录被清理）时回落到最后一页，
        // 否则管理员会看到一张空表，且前端分页按钮全部不可用。
        $page = min($page, $pageCount);

        $rows = $this->filtered(SendLog::query(), $campaign, $status)
            ->leftJoin('users', 'users.id', '=', SendLog::TABLE.'.user_id')
            ->select([
                SendLog::TABLE.'.id',
                SendLog::TABLE.'.user_id',
                SendLog::TABLE.'.campaign_type',
                SendLog::TABLE.'.email',
                SendLog::TABLE.'.status',
                SendLog::TABLE.'.error_message',
                SendLog::TABLE.'.sent_at',
                'users.username',
            ])
            ->orderByDesc(SendLog::TABLE.'.sent_at')
            ->orderByDesc(SendLog::TABLE.'.id')
            ->forPage($page, self::PER_PAGE)
            ->get();

        $items = [];

        foreach ($rows as $row) {
            /** @var SendLog $row */
            $items[] = [
                'id' => (int) $row->id,
                'userId' => (int) $row->user_id,
                'username' => (string) ($row->getAttribute('username') ?: ''),
                'email' => (string) $row->email,
                'campaign' => $row->campaign_type instanceof CampaignType
                    ? $row->campaign_type->value
                    : (string) $row->campaign_type,
                'status' => (string) $row->status,
                'error' => $row->error_message,
                // 服务端时区（与 Flarum / 站点一致）直接格式化，
                // 前端无需再处理时区换算。
                'sentAt' => $row->sent_at?->format('Y-m-d H:i:s'),
            ];
        }

        return Json::respond([
            'rows' => $items,
            'total' => $total,
            'page' => $page,
            'pageCount' => $pageCount,
        ]);
    }

    /**
     * 白名单过滤：campaign 只接受合法枚举值、status 只接受两种状态常量，
     * 未知值按"不筛选"处理——查询参数不可信，直接拼入等于自开侧门。
     */
    private function filtered(Builder $query, ?string $campaign, ?string $status): Builder
    {
        if ($campaign !== null) {
            $query->where(SendLog::TABLE.'.campaign_type', $campaign);
        }

        if ($status !== null) {
            $query->where(SendLog::TABLE.'.status', $status);
        }

        return $query;
    }
}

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

namespace Lcoy\RetentionMail\Forum\Controller;

use Carbon\Carbon;
use Flarum\Http\UrlGenerator;
use Flarum\User\User;
use Laminas\Diactoros\Response\RedirectResponse;
use Lcoy\RetentionMail\CampaignType;
use Lcoy\RetentionMail\Mail\UnsubscribeToken;
use Lcoy\RetentionMail\Model\RetentionSubscription;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * POST /retention-mail/unsubscribe — performs the unsubscribe.
 *
 * Two callers share this endpoint: the confirmation form (which carries the
 * token in its body, CSRF-protected page flow) and mail clients following
 * the RFC 8058 List-Unsubscribe-Post header (a bare POST with the token in
 * the query string — the route is CSRF-exempt because the HMAC signature is
 * the authentication, and a one-click POST has no session). Idempotent:
 * repeating it changes nothing.
 */
class UnsubscribeActionController implements RequestHandlerInterface
{
    public function __construct(
        protected UnsubscribeToken $tokens,
        protected UrlGenerator $url,
        protected ConnectionInterface $db,
        protected LoggerInterface $logger,
    ) {
    }

    public function handle(Request $request): ResponseInterface
    {
        // The one-click POST carries its parameters in the query string; the
        // form posts them in the body. Merge, body first, so a form value
        // can never be overridden by a crafted query string.
        $body = (array) $request->getParsedBody();

        [$userId, $campaign, $expires, $signature] = $this->tokenParts(
            array_merge($request->getQueryParams(), $body)
        );

        if ($userId > 0 && $this->tokens->isValid($userId, $campaign, $expires, $signature)) {
            $type = CampaignType::tryFrom($campaign);

            if ($type !== null) {
                $this->unsubscribe($userId, $type);
            }
        }

        // Back to the GET page: it shows the "done" state on success (it
        // re-checks the row) and the invalid-link state otherwise. A plain
        // 302 is what mail clients expect from a one-click POST.
        $query = http_build_query(['u' => $userId, 'c' => $campaign, 'x' => $expires, 's' => $signature]);

        return new RedirectResponse(
            $this->url->to('forum')->route('lcoy-retention-mail.unsubscribe').'?'.$query
        );
    }

    private function unsubscribe(int $userId, CampaignType $campaign): void
    {
        try {
            // 存在性检查与 UPSERT 放进同一事务并锁住用户行：用户恰好被删除时
            // 不会撞上外键约束，也不会留下只写了一半的状态。
            $this->db->transaction(function () use ($userId, $campaign): void {
                if (! User::query()->whereKey($userId)->lockForUpdate()->exists()) {
                    return;
                }

                // 统一走模型的单行 upsert：可与账户设置开关或发送时间戳首次建行并发。
                RetentionSubscription::recordUnsubscribe($userId, $campaign, Carbon::now());
            });
        } catch (QueryException $e) {
            // 该端点也服务邮件客户端的一键 POST：数据库异常时记录日志并
            // 继续跳回确认页（页面按真实状态渲染），不返回 500。
            try {
                $this->logger->error('[lcoy/retention-mail] unsubscribe write failed.', [
                    'user_id' => $userId,
                    'campaign' => $campaign->value,
                    'reason' => $e->getMessage(),
                ]);
            } catch (Throwable) {
                // 日志不可写时同样不能把一键退订变成 500。
            }
        }
    }

    /**
     * @return array{0: int, 1: string, 2: int, 3: string}
     */
    private function tokenParts(array $params): array
    {
        // 查询串可由任意客户端构造：值为数组时不能直接转字符串（会产生
        // Array to string conversion 警告），统一按"无效参数"处理。
        $text = static fn (mixed $value): string => is_scalar($value) ? (string) $value : '';

        return [
            (int) $text($params['u'] ?? 0),
            $text($params['c'] ?? ''),
            (int) $text($params['x'] ?? 0),
            $text($params['s'] ?? ''),
        ];
    }
}

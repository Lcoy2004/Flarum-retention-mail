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

use Flarum\Foundation\ValidationException;
use Flarum\Http\RequestUtil;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Lcoy\RetentionMail\Model\RetentionSubscription;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * 后台手动取消 / 恢复某位用户的留存邮件。
 *
 * 只写订阅伴随表，与用户自己点退订、或在账户设置里关开关走的是同一条
 * 路径：资格查询直接消费这两个标记，因此下一次运行立即生效，无需清缓存，
 * 也不会与用户自己的选择产生两套状态。
 */
class SuppressionController implements RequestHandlerInterface
{
    private const SCOPES = ['inactive', 'digest', 'all'];

    public function __construct(
        private readonly ConnectionInterface $db,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        RequestUtil::getActor($request)->assertAdmin();

        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];

        $userId = (int) ($body['userId'] ?? 0);
        $scope = is_string($body['scope'] ?? null) ? $body['scope'] : '';
        $suppressed = $body['suppressed'] ?? null;

        if ($userId <= 0) {
            throw new ValidationException(['userId' => 'Unknown user.']);
        }

        if (! in_array($scope, self::SCOPES, true)) {
            throw new ValidationException(['scope' => 'Scope must be one of: '.implode(', ', self::SCOPES).'.']);
        }

        if (! is_bool($suppressed)) {
            throw new ValidationException(['suppressed' => 'Suppressed must be a boolean.']);
        }

        // scope=all 会写两行。放进同一事务，避免中途失败后留下"只取消了一类"
        // 的半成品状态——管理员看到报错，名单却没完全按预期变化最容易混淆。
        $this->db->transaction(function () use ($userId, $scope, $suppressed): void {
            // 存在性检查与写入放在同一事务里，并锁住用户行：避免检查通过后
            // 用户恰好被删除，外键约束拒绝写入而返回 500。
            if (! User::query()->whereKey($userId)->lockForUpdate()->exists()) {
                throw new ValidationException(['userId' => 'Unknown user.']);
            }

            if ($scope === 'inactive' || $scope === 'all') {
                RetentionSubscription::setInactiveOptOut($userId, $suppressed);
            }

            if ($scope === 'digest' || $scope === 'all') {
                // 取消 = 明确关闭；恢复 = 明确开启（并清除链接退订标记），
                // 而不是回到 NULL——管理员在此处表达的是"现在要/不要发"，
                // 不应该被 digest.default_opt_in 的取值反转效果。
                RetentionSubscription::setDigestEnabled($userId, ! $suppressed);
            }
        });

        return Json::respond(['ok' => true, 'userId' => $userId, 'suppressed' => $suppressed]);
    }
}

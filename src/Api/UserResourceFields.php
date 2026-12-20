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

namespace Lcoy\RetentionMail\Api;

use Flarum\Api\Context;
use Flarum\Api\Schema;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Lcoy\RetentionMail\Model\RetentionSubscription;

/**
 * 在 Flarum 原生 users 资源上扩展周报订阅字段：
 * - 初始状态随论坛初始 payload（ForumResource 默认 include actor）一并下发；
 * - 保存走标准 PATCH /api/users/{id}（前端 user.save）；
 * - 仅本人可见、可写；
 * - 存储仍落在 subscriptions 表，读取时按 digest.default_opt_in 解析默认值。
 */
class UserResourceFields
{
    public function __construct(
        private readonly SettingsRepositoryInterface $settings,
    ) {
    }

    public function __invoke(): array
    {
        return [
            Schema\Boolean::make('retentionMailDigest')
                ->visible(fn (User $user, Context $context): bool => (int) $context->getActor()->id === (int) $user->id)
                ->writable(fn (User $user, Context $context): bool => $context->updating() && (int) $context->getActor()->id === (int) $user->id)
                ->get(function (User $user): bool {
                    $explicit = RetentionSubscription::digestEnabledFor($user->id);

                    return $explicit ?? (bool) $this->settings->get('lcoy-retention-mail.digest.default_opt_in');
                })
                ->set(function (User $user, ?bool $value): void {
                    if ($value !== null) {
                        RetentionSubscription::setDigestEnabled($user->id, $value);
                    }
                }),
        ];
    }
}

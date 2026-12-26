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

namespace Lcoy\RetentionMail\Campaign;

use Flarum\Http\UrlGenerator;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Lcoy\RetentionMail\Mail\UnsubscribeToken;

/**
 * 两个活动共用的骨架：受众分页、收件人语言、退订链接。
 *
 * 「谁到期」由子类的资格查询决定；其余流程完全一致，放在这里避免两份
 * 等价实现日后各自漂移。模板渲染与文案翻译由子类按需注入，不强迫两个
 * 活动共享同一套模板依赖。
 */
abstract class AbstractCampaign implements Campaign
{
    /** 退订路由前缀一次运行内不变，避免逐封重建路由 URL */
    private ?string $unsubscribeBase = null;

    /** 站点默认语言在本次运行内不变，避免逐封重复读取设置 */
    private ?string $defaultLocale = null;

    public function __construct(
        protected readonly SettingsRepositoryInterface $settings,
        protected readonly UnsubscribeToken $tokens,
        protected readonly UrlGenerator $url,
    ) {
    }

    public function audience(int $limit, int $page = 1): array
    {
        // 每页至少一人：避免 limit=0 触发除零或 LIMIT 0 返回空页。
        $limit = max(1, $limit);
        $total = $this->query()->count();
        $pageCount = max(1, (int) ceil($total / $limit));

        // 页码越界（手工改 URL，或翻页期间名单变化）回落最后一页。
        $page = min(max(1, $page), $pageCount);

        return [
            'total' => $total,
            'page' => $page,
            'pageCount' => $pageCount,
            // 无人可发时不必再跑一次收件人查询。
            'users' => $total === 0 ? new Collection() : $this->recipients($limit, [], ($page - 1) * $limit),
        ];
    }

    /**
     * 资格查询：当前所有到期收件人的基础集合。
     *
     * @return Builder<User>
     */
    abstract protected function query(): Builder;

    /**
     * 收件人的界面语言；未设置时回退站点默认语言。
     */
    protected function localeFor(User $user): string
    {
        return $user->getPreference('locale')
            ?: ($this->defaultLocale ??= (string) $this->settings->get('default_locale', 'en'));
    }

    /**
     * 本活动的带签名退订链接。
     */
    protected function unsubscribeUrl(User $user): string
    {
        $this->unsubscribeBase ??= (string) $this->url->to('forum')->route('lcoy-retention-mail.unsubscribe');

        return $this->unsubscribeBase.'?'.$this->tokens->for($user->id, $this->type());
    }
}

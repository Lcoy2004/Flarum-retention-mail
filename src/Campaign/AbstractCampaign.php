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
use Lcoy\RetentionMail\Model\RetentionSubscription;

/**
 * 两个活动共用的骨架：受众分页、收件人语言、退订链接。
 *
 * 「谁到期」由子类的资格查询决定；其余流程完全一致，放在这里避免两份
 * 等价实现日后各自漂移。模板渲染与文案翻译由子类按需注入，不强迫两个
 * 活动共享同一套模板依赖。
 */
abstract class AbstractCampaign implements Campaign
{
    public function __construct(
        protected readonly SettingsRepositoryInterface $settings,
        protected readonly UnsubscribeToken $tokens,
        protected readonly UrlGenerator $url,
    ) {
    }

    public function isPending(): bool
    {
        return $this->isEnabled() && $this->query()->exists();
    }

    public function pendingCount(): int
    {
        return (int) $this->query()->count();
    }

    public function recipients(int $limit, array $excludeUserIds = [], int $offset = 0): Collection
    {
        return $this->recipientsFromQuery($this->query(), $limit, $excludeUserIds, $offset);
    }

    public function audience(int $limit, int $page = 1): array
    {
        // 每页至少一人：避免 limit=0 触发除零或 LIMIT 0 返回空页。
        $limit = max(1, $limit);
        // 总数与当前页复用同一个资格查询，避免重复解析设置/构建子查询；
        // 召回邮件的 cutoff 以当前时间为基准，复用后总数与列表口径一致。
        $query = $this->query();
        $total = (clone $query)->count();
        $pageCount = max(1, (int) ceil($total / $limit));

        // 页码越界（手工改 URL，或翻页期间名单变化）回落最后一页。
        $page = min(max(1, $page), $pageCount);

        return [
            'total' => $total,
            'page' => $page,
            'pageCount' => $pageCount,
            // 无人可发时不必再跑一次收件人查询；计数用的是 clone，原查询
            // 未被消耗，直接取出当前页即可。
            'users' => $total === 0
                ? new Collection()
                : $this->recipientsFromQuery($query, $limit, [], ($page - 1) * $limit),
        ];
    }

    /**
     * 从已构建好的资格查询取出收件人，供 recipients() 与 audience() 共用。
     *
     * @param Builder<User> $query
     * @return Collection<int, User>
     */
    private function recipientsFromQuery(Builder $query, int $limit, array $excludeUserIds, int $offset): Collection
    {
        if ($excludeUserIds !== []) {
            $query->whereNotIn('users.id', $excludeUserIds);
        }

        /** @var Collection<int, User> $recipients */
        $recipients = $this->orderRecipients($query)
            ->offset($offset)
            ->limit($limit)
            ->get();

        return $recipients;
    }

    /**
     * 资格查询：当前所有到期收件人的基础集合。
     *
     * @return Builder<User>
     */
    abstract protected function query(): Builder;

    /**
     * 收件人排序：默认按用户 id 稳定分页；子类可按自身到期的紧迫程度覆盖。
     */
    protected function orderRecipients(Builder $query): Builder
    {
        return $query->orderBy('users.id');
    }

    /**
     * 受众查询的公共起点：确认且非空邮箱、左联订阅表并带出指定订阅列。
     * 子类在此基础上添加各自的资格条件，避免两套复制粘贴的联表条件漂移。
     */
    protected function audienceQuery(string $subscriptionColumn): Builder
    {
        return User::query()
            ->select('users.*')
            ->addSelect('s.'.$subscriptionColumn.' as subscription_'.$subscriptionColumn)
            ->where('is_email_confirmed', true)
            // 邮箱为空（异常数据或被匿名化的账户）无法投递，不纳入收件人；
            // MySQL 中 NULL <> '' 为假，空值与 NULL 一并排除。
            ->where('users.email', '<>', '')
            ->leftJoin(RetentionSubscription::TABLE.' as s', 's.user_id', '=', 'users.id');
    }

    /**
     * 收件人的界面语言；未设置时回退站点默认语言。
     */
    protected function localeFor(User $user): string
    {
        return $user->getPreference('locale') ?: (string) $this->settings->get('default_locale', 'en');
    }

    /**
     * 本活动的带签名退订链接。
     */
    protected function unsubscribeUrl(User $user): string
    {
        return $this->url->to('forum')->route('lcoy-retention-mail.unsubscribe')
            .'?'.$this->tokens->for($user->id, $this->type());
    }
}

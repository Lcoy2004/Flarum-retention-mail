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

use Carbon\Carbon;
use Flarum\Http\UrlGenerator;
use Flarum\Locale\TranslatorInterface;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use Lcoy\RetentionMail\CampaignType;
use Lcoy\RetentionMail\Mail\MailPayload;
use Lcoy\RetentionMail\Mail\TemplateRenderer;
use Lcoy\RetentionMail\Mail\UnsubscribeToken;
use Lcoy\RetentionMail\Model\RetentionSubscription;

/**
 * 召回邮件：发给长时间未活跃的用户。
 *
 * 判定条件：last_seen_at 超过阈值（从未登录则以 joined_at 计）、注册时间
 * 足够久、不在排除用户组、未退订召回，且自上次召回已过去完整阈值周期。
 */
class InactiveCampaign extends AbstractCampaign
{
    private const PREFIX = 'lcoy-retention-mail.inactive.';

    /** @var array<string, array{subject: string, body: string, text: string}> */
    private array $templatesByLocale = [];

    /** 本次运行内不变，避免每批取人时重复读取设置与解析排除组 */
    private ?int $daysThreshold = null;
    private ?int $minRegisteredDays = null;
    /** @var int[]|null */
    private ?array $excludedGroups = null;

    public function __construct(
        SettingsRepositoryInterface $settings,
        private readonly TemplateRenderer $renderer,
        UnsubscribeToken $tokens,
        UrlGenerator $url,
        private readonly TranslatorInterface $translator,
    ) {
        parent::__construct($settings, $tokens, $url);
    }

    public function type(): CampaignType
    {
        return CampaignType::Inactive;
    }

    public function isEnabled(): bool
    {
        return (bool) $this->settings->get(self::PREFIX.'enabled');
    }

    protected function orderRecipients(Builder $query): Builder
    {
        // raw 片段绕过语法器的表前缀包装，因此不写表名：本查询里
        // last_seen_at 只存在于 users 表（见 query()）。
        return $query
            ->orderByRaw('last_seen_at IS NULL DESC, last_seen_at ASC')
            ->orderBy('users.id');
    }

    public function compose(User $user): MailPayload
    {
        $placeholders = $this->renderer->placeholders($user, $this->unsubscribeUrl($user));

        // 与核心通知邮件/周报一致：有自己语言的收件人使用该语言的默认模板，
        // 每个 locale 的模板在单次运行内只解析一次（命中缓存时无需切换翻译器语言）。
        $locale = $this->localeFor($user);
        $templates = $this->templatesByLocale[$locale] ?? $this->loadTemplatesFor($locale);

        return new MailPayload(
            $this->renderer->renderSubject($templates['subject'], $placeholders),
            $this->renderer->renderHtml($templates['body'], $placeholders),
            $this->renderer->renderSubject($templates['text'], $placeholders),
            $placeholders['{unsubscribe_url}'],
        );
    }

    public function shouldStillReceive(User $user): bool
    {
        if (! $this->isEnabled()) {
            return false;
        }

        // 收件人查询已联表选中订阅状态时直接复用，避免逐封再查一次。
        $attributes = $user->getAttributes();

        if (array_key_exists('subscription_inactive_reminder_opted_out', $attributes)) {
            return ! (bool) $attributes['subscription_inactive_reminder_opted_out'];
        }

        $subscription = RetentionSubscription::for($user->id);

        return $subscription === null || ! $subscription->inactive_reminder_opted_out;
    }

    public function recordSent(User $user): void
    {
        RetentionSubscription::markInactiveReminderSent($user->id, Carbon::now());
    }

    /**
     * 共用资格查询。days_threshold 同时充当召回周期：刚发过召回的用户需要
     * 再等一个完整阈值周期才会重新符合条件。
     */
    protected function query(): Builder
    {
        $days = $this->daysThreshold ??= max(1, (int) $this->settings->get(self::PREFIX.'days_threshold', 30));
        $minRegisteredDays = $this->minRegisteredDays ??= max(0, (int) $this->settings->get(self::PREFIX.'min_registered_days', 7));
        $now = Carbon::now();
        $cutoff = $now->copy()->subDays($days);
        $registeredBefore = $now->copy()->subDays($minRegisteredDays);

        $query = $this->audienceQuery('inactive_reminder_opted_out')
            ->where('joined_at', '<=', $registeredBefore)
            ->where(function (Builder $inner) use ($cutoff) {
                $inner
                    ->where('last_seen_at', '<', $cutoff)
                    ->orWhere(function (Builder $neverSeen) use ($cutoff) {
                        // 从未登录：按注册时间回退。
                        $neverSeen->whereNull('last_seen_at')->where('joined_at', '<', $cutoff);
                    });
            });

        $excludedGroups = $this->excludedGroups();

        if ($excludedGroups !== []) {
            $query->whereNotIn('users.id', function (Builder $q) use ($excludedGroups) {
                $q->select('user_id')->from('group_user')->whereIn('group_id', $excludedGroups);
            });
        }

        return $query
            ->where(function (Builder $inner) {
                $inner
                    ->whereNull('s.inactive_reminder_opted_out')
                    ->orWhere('s.inactive_reminder_opted_out', false);
            })
            ->where(function (Builder $inner) use ($cutoff) {
                $inner
                    ->whereNull('s.last_inactive_reminder_at')
                    ->orWhere('s.last_inactive_reminder_at', '<', $cutoff);
            });
    }

    /**
     * @return int[]
     */
    private function excludedGroups(): array
    {
        if ($this->excludedGroups !== null) {
            return $this->excludedGroups;
        }

        $raw = (string) $this->settings->get(self::PREFIX.'exclude_groups', '');

        return $this->excludedGroups = array_values(array_filter(array_map(
            static fn (string $id): int => (int) trim($id),
            explode(',', $raw)
        ), static fn (int $id): bool => $id > 0));
    }

    /**
     * 按语言构建模板并缓存：仅在首次遇到该语言时临时切换翻译器语言。
     *
     * @return array{subject: string, body: string, text: string}
     */
    private function loadTemplatesFor(string $locale): array
    {
        $previous = $this->translator->getLocale();
        $switched = $previous !== $locale;

        if ($switched) {
            $this->translator->setLocale($locale);
        }

        try {
            return $this->templatesByLocale[$locale] = $this->loadTemplates();
        } finally {
            if ($switched) {
                $this->translator->setLocale($previous);
            }
        }
    }

    /**
     * 当前语言下管理员的模板，设置留空时回退到内置翻译默认值。
     *
     * @return array{subject: string, body: string, text: string}
     */
    private function loadTemplates(): array
    {
        $trans = fn (string $key): string => (string) $this->translator->trans('lcoy-retention-mail.mail.inactive.'.$key);
        $subject = trim((string) $this->settings->get(self::PREFIX.'subject'));
        $body = trim((string) $this->settings->get(self::PREFIX.'body_html'));

        return [
            'subject' => $subject !== '' ? $subject : $trans('subject_default'),
            'body' => $body !== '' ? $body : $trans('body_default'),
            // 纯文本没有后台配置项：始终跟随 HTML 正文的语言默认值。
            'text' => $trans('text_default'),
        ];
    }
}

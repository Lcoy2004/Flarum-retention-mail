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

use Flarum\Http\Controller\AbstractHtmlController;
use Flarum\Http\UrlGenerator;
use Flarum\Locale\TranslatorInterface;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Lcoy\RetentionMail\CampaignType;
use Lcoy\RetentionMail\Mail\UnsubscribeToken;
use Lcoy\RetentionMail\Model\RetentionSubscription;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * GET /retention-mail/unsubscribe — the confirmation page.
 *
 * A GET is deliberately inert (the change happens on POST): mail-scanner
 * prefetchers and link previews can hit this URL all they like, nothing is
 * unsubscribed until the holder of the signed link confirms — or a mail
 * client exercises the RFC 8058 one-click POST.
 */
class UnsubscribeViewController extends AbstractHtmlController
{
    public function __construct(
        protected Factory $view,
        protected UnsubscribeToken $tokens,
        protected TranslatorInterface $translator,
        protected SettingsRepositoryInterface $settings,
        protected UrlGenerator $url,
    ) {
    }

    protected function render(Request $request): View
    {
        $query = $request->getQueryParams();

        [$userId, $campaign, $expires, $signature] = $this->tokenParts($query);
        $campaignType = CampaignType::tryFrom($campaign);

        if ($campaignType === null
            || $userId <= 0
            || ! $this->tokens->isValid($userId, $campaign, $expires, $signature)
            // 只做存在性判断：邮件扫描器的预取会高频命中这个地址，没必要
            // 为它取整行 users 数据。
            || ! User::query()->whereKey($userId)->exists()) {
            return $this->view->make('lcoy-retention-mail::invalid')
                ->with('settingsLink', $this->settingsLink());
        }

        $subscription = RetentionSubscription::for($userId);

        if ($subscription !== null && $this->alreadyHandled($subscription, $campaignType)) {
            return $this->view->make('lcoy-retention-mail::done')
                ->with('campaign', $this->campaignLabel($campaignType))
                ->with('settingsLink', $this->settingsLink());
        }

        return $this->view->make('lcoy-retention-mail::confirm')
            ->with('campaign', $this->campaignLabel($campaignType))
            ->with('forumTitle', (string) $this->settings->get('forum_title'))
            ->with('token', [
                'u' => (string) $userId,
                'c' => $campaign,
                'x' => (string) $expires,
                's' => $signature,
            ])
            ->with('csrfToken', $request->getAttribute('session')->token());
    }

    private function alreadyHandled(RetentionSubscription $subscription, CampaignType $campaign): bool
    {
        return $campaign === CampaignType::Digest
            ? $subscription->digest_enabled === false
            : $subscription->inactive_reminder_opted_out;
    }

    private function campaignLabel(CampaignType $campaign): string
    {
        return (string) $this->translator->trans('lcoy-retention-mail.mail.unsubscribe.campaign_'.$campaign->value);
    }

    private function settingsLink(): string
    {
        return (string) $this->url->to('forum')->route('settings');
    }

    /**
     * @return array{0: int, 1: string, 2: int, 3: string}
     */
    private function tokenParts(array $query): array
    {
        // 查询串可由任意客户端构造：值为数组时不能直接转字符串（会产生
        // Array to string conversion 警告），统一按"无效参数"处理。
        $text = static fn (mixed $value): string => is_scalar($value) ? (string) $value : '';

        return [
            (int) $text($query['u'] ?? 0),
            $text($query['c'] ?? ''),
            (int) $text($query['x'] ?? 0),
            $text($query['s'] ?? ''),
        ];
    }
}

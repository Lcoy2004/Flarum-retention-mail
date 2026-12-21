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
use Illuminate\Database\Eloquent\Collection;
use Lcoy\RetentionMail\CampaignType;
use Lcoy\RetentionMail\Digest\DigestAnchor;
use Lcoy\RetentionMail\Digest\DigestContent;
use Lcoy\RetentionMail\Mail\MailPayload;
use Lcoy\RetentionMail\Mail\TemplateRenderer;
use Lcoy\RetentionMail\Mail\UnsubscribeToken;
use Lcoy\RetentionMail\Model\RetentionSubscription;

/**
 * The weekly forum digest.
 *
 * Eligibility is anchored on the current weekly cut point (see DigestAnchor):
 * a subscriber is due when their last digest predates it and they were a
 * member by then. When the command runs is decided by Flarum's scheduler
 * (extend.php); this class only answers "who is due" and renders one
 * consistent digest for the whole week. The community-wide blocks (active
 * discussions, statistics) are queried once per run; the per-recipient blocks
 * (followed discussions, interactions) make the body different per mail, so
 * the body is rebuilt per recipient. Subjects are memoised per locale and only
 * the placeholders vary — including between the HTML and plain-text renderings.
 */
class DigestCampaign implements Campaign
{
    private const PREFIX = 'lcoy-retention-mail.digest.';

    /** @var array<string, string> 每语言的主题，不随收件人变化 */
    private array $subjectByLocale = [];

    /**
     * 与收件人无关的区块，一次运行只查询一次。属性注解保持完整 shape：
     * compose() 里取出的每个键都由此获得精确类型，而不是 mixed。
     *
     * @var array{
     *     sendPoint: Carbon,
     *     activeDiscussions: Collection<int, \Flarum\Discussion\Discussion>|null,
     *     stats: array{discussions: int, replies: int, members: int, activeUsers: int}|null,
     * }|null
     */
    private ?array $sectionData = null;

    public function __construct(
        private readonly SettingsRepositoryInterface $settings,
        private readonly TemplateRenderer $renderer,
        private readonly UnsubscribeToken $tokens,
        private readonly UrlGenerator $url,
        private readonly TranslatorInterface $translator,
        private readonly DigestContent $content,
        private readonly DigestAnchor $anchor,
    ) {
    }

    public function type(): CampaignType
    {
        return CampaignType::Digest;
    }

    public function isPending(): bool
    {
        if (! (bool) $this->settings->get(self::PREFIX.'enabled')) {
            return false;
        }

        return $this->query()->exists();
    }

    public function isEnabled(): bool
    {
        return (bool) $this->settings->get(self::PREFIX.'enabled');
    }

    public function audience(int $limit, int $page = 1): array
    {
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

    public function recipients(int $limit, array $excludeUserIds = [], int $offset = 0): Collection
    {
        $query = $this->query();

        if ($excludeUserIds !== []) {
            $query->whereNotIn('users.id', $excludeUserIds);
        }

        /** @var Collection<int, User> $recipients */
        $recipients = $query->orderBy('users.id')->offset($offset)->limit($limit)->get();

        return $recipients;
    }

    public function compose(User $user): MailPayload
    {
        $locale = $user->getPreference('locale') ?: (string) $this->settings->get('default_locale', 'en');

        // 收件人按自己的语言收到周报，与核心通知邮件一致。
        // 「关注的主题」「本周互动」因人而异，所以正文按人构建；
        // 与收件人无关的区块（活跃讨论、统计）仍在 sectionData() 里
        // 按运行缓存，不会重复查询。
        $previous = $this->translator->getLocale();
        $this->translator->setLocale($locale);

        try {
            $global = $this->sectionData();
            $personal = $this->personalData($user);
            $subject = $this->subjectFor($locale);
            $body = $this->buildBody($global, $personal);
            $text = $this->buildText($global, $personal);
        } finally {
            $this->translator->setLocale($previous);
        }

        $placeholders = $this->renderer->placeholders($user, $this->unsubscribeUrl($user));

        return new MailPayload(
            $this->renderer->renderSubject($subject, $placeholders),
            $this->renderer->renderHtml($body, $placeholders),
            $this->renderer->renderSubject($text, $placeholders),
            $placeholders['{unsubscribe_url}'],
        );
    }

    public function shouldStillReceive(User $user): bool
    {
        if (! (bool) $this->settings->get(self::PREFIX.'enabled')) {
            return false;
        }

        if ($this->systemEmailOptedOut($user)) {
            return false;
        }

        // 收件人查询已联表选中订阅状态时直接复用，避免逐封再查一次。
        $attributes = $user->getAttributes();

        if (array_key_exists('subscription_digest_enabled', $attributes)) {
            $explicit = $attributes['subscription_digest_enabled'];

            return $explicit === null
                ? (bool) $this->settings->get(self::PREFIX.'default_opt_in')
                : (bool) $explicit;
        }

        $subscription = RetentionSubscription::for($user->id);

        if ($subscription === null) {
            return (bool) $this->settings->get(self::PREFIX.'default_opt_in');
        }

        return $subscription->digest_enabled
            ?? (bool) $this->settings->get(self::PREFIX.'default_opt_in');
    }

    /**
     * Flarum has no single "emails on/off" switch: the notification grid
     * stores one `notify_<type>_email` preference per notification type. A
     * user who switched every email checkbox off has explicitly asked not to
     * be emailed by the forum, so the digest honours that too.
     *
     * Only an all-off state counts, and only when at least one flag was set
     * explicitly — otherwise a forum whose defaults are all off would
     * silently suppress every subscriber who never opened the grid.
     */
    private function systemEmailOptedOut(User $user): bool
    {
        $flags = [];

        foreach ($user->preferences as $key => $value) {
            if (str_starts_with((string) $key, 'notify_') && str_ends_with((string) $key, '_email')) {
                $flags[(string) $key] = (bool) $value;
            }
        }

        if ($flags === [] || in_array(true, $flags, true)) {
            return false;
        }

        $stored = json_decode((string) $user->getRawOriginal('preferences'), true);

        if (! is_array($stored)) {
            return false;
        }

        foreach (array_keys($flags) as $key) {
            if (array_key_exists($key, $stored)) {
                return true;
            }
        }

        return false;
    }

    public function recordSent(User $user): void
    {
        RetentionSubscription::markDigestSent($user->id, Carbon::now());
    }

    /**
     * Subscribers for the current send point: digest on (explicitly, or by
     * default when they never chose), not unsubscribed, not yet served this
     * week, and already a member when the week's digest was cut.
     */
    private function query(): Builder
    {
        $sendPoint = $this->anchor->sendPoint();
        $defaultOptIn = (bool) $this->settings->get(self::PREFIX.'default_opt_in');

        return User::query()
            ->select('users.*')
            ->addSelect('s.digest_enabled as subscription_digest_enabled')
            ->where('is_email_confirmed', true)
            ->where('joined_at', '<=', $sendPoint)
            ->leftJoin(RetentionSubscription::TABLE.' as s', 's.user_id', '=', 'users.id')
            ->where(function (Builder $inner) use ($defaultOptIn) {
                // NULL digest_enabled means "inherit the default": the row
                // usually exists only because a reminder timestamp was set.
                if ($defaultOptIn) {
                    $inner->whereNull('s.digest_enabled')->orWhere('s.digest_enabled', true);
                } else {
                    $inner->where('s.digest_enabled', true);
                }
            })
            ->where(function (Builder $inner) use ($sendPoint) {
                $inner
                    ->whereNull('s.last_digest_sent_at')
                    ->orWhere('s.last_digest_sent_at', '<', $sendPoint);
            });
    }

    /**
     * 主题按语言缓存；正文因含个性化区块，改为每人构建。
     */
    private function subjectFor(string $locale): string
    {
        return $this->subjectByLocale[$locale] ??= $this->slot('subject', 'subject_default');
    }

    /**
     * 与收件人无关的区块，一次运行只查询一次。
     *
     * A disabled section is null (rendered nowhere); an enabled but empty
     * one is an empty collection (rendered with the "nothing this week"
     * label) — the two states must stay distinguishable.
     *
     * @return array{
     *     sendPoint: Carbon,
     *     activeDiscussions: Collection<int, \Flarum\Discussion\Discussion>|null,
     *     stats: array{discussions: int, replies: int, members: int, activeUsers: int}|null,
     * }
     */
    private function sectionData(): array
    {
        if ($this->sectionData !== null) {
            return $this->sectionData;
        }

        $sendPoint = $this->anchor->sendPoint();
        $enabled = $this->content->enabledSections();
        $max = max(1, (int) $this->settings->get(self::PREFIX.'max_discussions', 8));

        $activeDiscussions = in_array(DigestContent::SECTION_ACTIVE, $enabled, true)
            ? $this->content->activeDiscussions($sendPoint, $max)
            : null;

        $stats = in_array(DigestContent::SECTION_STATS, $enabled, true)
            ? $this->content->stats($sendPoint)
            : null;

        // 显式键而非 compact()：让返回类型与 PHPDoc 的 array shape 严格对上。
        return $this->sectionData = [
            'sendPoint' => $sendPoint,
            'activeDiscussions' => $activeDiscussions,
            'stats' => $stats,
        ];
    }

    /**
     * 因人而异的区块：关注的主题、本周收到的赞与新增关注者。
     *
     * 关闭的区块为 null（不渲染），启用但为空时渲染空态文案。
     *
     * @return array{
     *     followed: Collection<int, \Flarum\Discussion\Discussion>|null,
     *     interactions: array{likes: int, followers: int}|null,
     * }
     */
    private function personalData(User $user): array
    {
        $sendPoint = $this->anchor->sendPoint();
        $enabled = $this->content->enabledSections();
        $max = max(1, (int) $this->settings->get(self::PREFIX.'max_discussions', 8));

        return [
            'followed' => in_array(DigestContent::SECTION_FOLLOWED, $enabled, true)
                ? $this->content->followedDiscussions($user, $sendPoint, $max)
                : null,
            'interactions' => in_array(DigestContent::SECTION_INTERACTIONS, $enabled, true)
                ? $this->content->interactions($user, $sendPoint)
                : null,
        ];
    }

    private function buildBody(array $data, array $personal): string
    {
        $trans = $this->t(...);
        $range = $data['sendPoint']->copy()->subDays(7)->format('Y-m-d').' – '.$data['sendPoint']->format('Y-m-d');

        $sections = '';

        if ($personal['followed'] !== null) {
            $sections .= $this->discussionSection($trans('section_followed_discussions'), $personal['followed'], $trans('empty_followed'));
        }

        if ($data['activeDiscussions'] !== null) {
            $sections .= $this->discussionSection($trans('section_active_discussions'), $data['activeDiscussions'], $trans('empty_discussions'));
        }

        if ($personal['interactions'] !== null) {
            $sections .= $this->interactionsSection($personal['interactions']);
        }

        $stats = $data['stats'];

        if ($stats !== null) {
            $cell = static fn (int $value, string $label): string => sprintf(
                '<td align="center" width="25%%" style="padding:14px 0;">'.
                    '<div style="font-size:20px;line-height:1.2;font-weight:700;color:#1a1a1a;">%s</div>'.
                    '<div style="margin-top:4px;font-size:12px;line-height:1.4;color:#6b7280;">%s</div>'.
                '</td>',
                number_format($value),
                htmlspecialchars($label, ENT_QUOTES, 'UTF-8')
            );

            $sections .= $this->sectionFrame($trans('section_stats'), sprintf(
                '<table role="presentation" width="100%%" cellpadding="0" cellspacing="0" border="0" style="margin-top:10px;border-collapse:collapse;"><tr>%s<!--'."\n".'-->%s<!--'."\n".'-->%s<!--'."\n".'-->%s</tr></table>',
                $cell($stats['discussions'], $trans('stat_discussions')),
                $cell($stats['replies'], $trans('stat_replies')),
                $cell($stats['members'], $trans('stat_members')),
                $cell($stats['activeUsers'], $trans('stat_active_users'))
            ));
        }

        $greeting = $this->escape($trans('greeting'));
        $header = $this->escape($trans('digest_header', ['range' => $range]));
        // 「为什么收到这封邮件」是群发邮件的规范要求，也让人更愿意相信它。
        $reason = $this->escape($trans('footer_reason'));

        // 版式说明（面向邮件客户端，而非浏览器）：
        // - 全 table 布局：Outlook 用 Word 引擎，flex/grid 完全不支持；
        // - 样式全部内联：Gmail 与部分企业网关会剥离 <head> 里的 <style>；
        // - 600px 上限 + MSO 条件注释：Outlook 不认 max-width，靠注释给固定宽度；
        // - preheader：收件箱列表里显示的那行摘要，不设则会抓到页脚文字；
        // - 不引用任何外部图片/背景图：Outlook 不支持背景图，且外链图片默认被拦截；
        // - color-scheme 声明浅色：避免客户端自动反色把品牌色反转；
        // - 颜色全部来自 {theme_color} 占位符（站点主题色），不写死品牌色。
        return <<<HTML
        <!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">
        <html xmlns="http://www.w3.org/1999/xhtml">
        <head>
        <meta http-equiv="Content-Type" content="text/html; charset=utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta http-equiv="X-UA-Compatible" content="IE=edge">
        <meta name="x-apple-disable-message-reformatting">
        <meta name="color-scheme" content="light">
        <meta name="supported-color-schemes" content="light">
        <title>{forum_title}</title>
        </head>
        <body style="margin:0;padding:0;width:100%;background-color:#f5f6f7;-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%;">
        <div style="display:none;max-height:0;max-width:0;overflow:hidden;opacity:0;color:#f5f6f7;font-size:1px;line-height:1px;mso-hide:all;">{$header} · {forum_title}</div>
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f5f6f7;border-collapse:collapse;">
            <tr>
                <td align="center" style="padding:28px 12px;">
                    <!--[if mso]><table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0"><tr><td><![endif]-->
                    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;background-color:#ffffff;border:1px solid #e6e8eb;border-radius:6px;border-collapse:collapse;mso-table-lspace:0pt;mso-table-rspace:0pt;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,'Helvetica Neue',Arial,'PingFang SC','Hiragino Sans GB','Microsoft YaHei',sans-serif;">
                        <tr>
                            <td style="height:3px;background-color:{theme_color};font-size:0;line-height:0;">&nbsp;</td>
                        </tr>
                        <tr>
                            <td style="padding:24px 30px 0;">
                                <a href="{forum_url}" style="font-size:15px;line-height:1.4;font-weight:600;color:{theme_color};text-decoration:none;">{forum_title}</a>
                            </td>
                        </tr>
                        <tr>
                            <td style="padding:12px 30px 0;">
                                <div style="font-size:24px;line-height:1.4;font-weight:700;color:#1a1a1a;letter-spacing:-.01em;">{$header}</div>
                            </td>
                        </tr>
                        <tr>
                            <td style="padding:16px 30px 0;font-size:16px;line-height:1.75;color:#333333;">
                                <p style="margin:0 0 16px;">{$greeting}</p>
                                {$this->slot('intro_html', 'intro_default')}
                            </td>
                        </tr>
                        {$sections}
                        <tr>
                            <td style="padding:16px 30px 26px;font-size:15px;line-height:1.75;color:#333333;">
                                {$this->slot('footer_html', 'footer_default')}
                            </td>
                        </tr>
                        <tr>
                            <td style="padding:0 30px 30px;">
                                <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;">
                                    <tr>
                                        <td style="background-color:{theme_color_contrast};border-radius:5px;">
                                            <a href="{login_url}" style="display:inline-block;padding:12px 24px;font-size:15px;line-height:1.2;font-weight:600;color:#ffffff;text-decoration:none;">{$this->escape($trans('visit_link'))}</a>
                                        </td>
                                    </tr>
                                </table>
                            </td>
                        </tr>
                        <tr>
                            <td style="padding:18px 30px;border-top:1px solid #eceef1;font-size:12px;line-height:1.8;color:#6b7280;">
                                {$reason}<br>
                                <a href="{forum_url}" style="color:#6b7280;text-decoration:none;">{forum_url}</a> &middot;
                                <a href="{unsubscribe_url}" style="color:#6b7280;text-decoration:underline;">{$this->escape($trans('unsubscribe_link'))}</a>
                            </td>
                        </tr>
                    </table>
                    <!--[if mso]></td></tr></table><![endif]-->
                </td>
            </tr>
        </table>
        </body>
        </html>
        HTML;
    }

    private function buildText(array $data, array $personal): string
    {
        $trans = $this->t(...);
        $plain = static fn (string $html): string => trim((string) preg_replace('/\R{2,}/', "\n\n", html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8')));

        $lines = [
            $trans('digest_header', ['range' => $data['sendPoint']->copy()->subDays(7)->format('Y-m-d').' – '.$data['sendPoint']->format('Y-m-d')]),
            '',
            $trans('greeting'),
            '',
            $plain($this->slot('intro_html', 'intro_default')),
            '',
        ];

        if ($personal['followed'] !== null) {
            $lines = [...$lines, ...$this->discussionLines($personal['followed'], $trans('section_followed_discussions'), $trans, $trans('empty_followed'))];
        }

        if ($data['activeDiscussions'] !== null) {
            $lines = [...$lines, ...$this->discussionLines($data['activeDiscussions'], $trans('section_active_discussions'), $trans)];
        }

        if ($personal['interactions'] !== null) {
            $lines[] = '';
            $lines[] = strtoupper($trans('section_interactions'));
            $lines[] = '';
            $lines[] = sprintf(
                '%s %d | %s %d',
                $trans('stat_likes_received'), $personal['interactions']['likes'],
                $trans('stat_new_followers'), $personal['interactions']['followers']
            );
        }

        $stats = $data['stats'];

        if ($stats !== null) {
            $lines[] = '';
            $lines[] = strtoupper($trans('section_stats'));
            $lines[] = '';
            $lines[] = sprintf(
                '%s %d | %s %d | %s %d | %s %d',
                $trans('stat_discussions'), $stats['discussions'],
                $trans('stat_replies'), $stats['replies'],
                $trans('stat_members'), $stats['members'],
                $trans('stat_active_users'), $stats['activeUsers']
            );
        }

        $footerText = $plain($this->slot('footer_html', 'footer_default'));

        if ($footerText !== '') {
            $lines[] = '';
            $lines[] = $footerText;
        }

        $lines[] = '';
        $lines[] = '{forum_url}';
        $lines[] = $trans('unsubscribe_link').': {unsubscribe_url}';

        return implode("\n", $lines);
    }

    /**
     * Plain-text entries for one list of discussions (shared by sections).
     *
     * @param Collection<int, \Flarum\Discussion\Discussion> $discussions
     * @param string|null $emptyLabel 空列表时的提示语，默认复用通用文案
     * @return string[]
     */
    private function discussionLines(Collection $discussions, string $label, callable $trans, ?string $emptyLabel = null): array
    {
        if ($discussions->isEmpty()) {
            return ['', strtoupper($label), '', '- '.($emptyLabel ?? $trans('empty_discussions'))];
        }

        $block = ['', strtoupper($label), ''];

        foreach ($discussions as $discussion) {
            $block[] = sprintf(
                '- %s (%s %s, %d %s)',
                $discussion->title,
                $trans('by'),
                $discussion->user->display_name ?? $trans('deleted_user'),
                // comment_count includes the opening post; replies exclude it.
                max(0, (int) $discussion->comment_count - 1),
                $trans('replies')
            );
        }

        return $block;
    }

    /**
     * A titled block of discussion links for the HTML body.
     */
    private function discussionSection(string $title, Collection $discussions, string $emptyLabel): string
    {
        if ($discussions->isEmpty()) {
            return $this->sectionFrame($title, '<p style="margin:10px 0 0;font-size:14px;line-height:1.6;color:#6b7280;">'.$this->escape($emptyLabel).'</p>');
        }

        $trans = $this->t(...);

        $rows = '';

        /** @var \Flarum\Discussion\Discussion $discussion */
        foreach ($discussions as $discussion) {
            $author = $discussion->user->display_name ?? $trans('deleted_user');

            $rows .= sprintf(
                '<tr><td style="padding:12px 0;border-bottom:1px solid #f2f3f5;">'.
                    '<a href="%s" style="color:{theme_color};font-size:16px;font-weight:500;line-height:1.45;text-decoration:none;">%s</a>'.
                    '<div style="margin-top:3px;font-size:13px;line-height:1.5;color:#6b7280;">%s %s &middot; %d %s</div>'.
                '</td></tr>'."\n",
                htmlspecialchars($this->content->discussionUrl($discussion), ENT_QUOTES, 'UTF-8'),
                htmlspecialchars((string) $discussion->title, ENT_QUOTES, 'UTF-8'),
                htmlspecialchars($trans('by'), ENT_QUOTES, 'UTF-8'),
                htmlspecialchars((string) $author, ENT_QUOTES, 'UTF-8'),
                // comment_count includes the opening post; replies exclude it.
                max(0, (int) $discussion->comment_count - 1),
                htmlspecialchars($trans('replies'), ENT_QUOTES, 'UTF-8')
            );
        }

        return $this->sectionFrame(
            $title,
            '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">'.$rows.'</table>'
        );
    }

    /**
     * 本周互动：收到的赞与新增关注者，两个数字并排。
     *
     * @param array{likes: int, followers: int} $counts
     */
    private function interactionsSection(array $counts): string
    {
        $trans = $this->t(...);

        $cell = static fn (int $value, string $label): string => sprintf(
            '<td align="center" width="50%%" style="padding:12px 0;">'.
                '<div style="font-size:26px;line-height:1.2;font-weight:700;color:{theme_color};">%s</div>'.
                '<div style="margin-top:4px;font-size:12px;line-height:1.4;color:#6b7280;">%s</div>'.
            '</td>',
            number_format($value),
            htmlspecialchars($label, ENT_QUOTES, 'UTF-8')
        );

        return $this->sectionFrame($trans('section_interactions'), sprintf(
            '<table role="presentation" width="100%%" cellpadding="0" cellspacing="0" border="0" style="margin-top:10px;border-collapse:collapse;"><tr>%s%s</tr></table>',
            $cell($counts['likes'], $trans('stat_likes_received')),
            $cell($counts['followers'], $trans('stat_new_followers'))
        ));
    }

    private function sectionFrame(string $title, string $inner): string
    {
        // 标题下划线用单元格边框而非块级元素的 border：Outlook 的 Word
        // 引擎对 div 边框支持不可靠，td 边框则稳定。用中性灰细线而不是
        // 彩色粗线，保持与论坛邮件一致的克制观感。
        // 末尾换行：让各区块在源码里分行，避免整封邮件压成一条超长行
        // （RFC 5322 建议单行不超过 998 字符；tr 之间换行不影响渲染）。
        return sprintf(
            '<tr><td style="padding:26px 32px 0;">'.
                '<table role="presentation" width="100%%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;"><tr>'.
                    '<td style="padding:0 0 6px;border-bottom:1px solid #eceef1;font-size:14px;line-height:1.4;font-weight:700;color:#1a1a1a;">%s</td>'.
                '</tr></table>'.
            '%s'.
            '</td></tr>'."\n",
            htmlspecialchars($title, ENT_QUOTES, 'UTF-8'),
            $inner
        );
    }

    /**
     * An admin-editable template slot: the setting when filled, the locale
     * default otherwise. Returned as-is (admin HTML) — placeholders inside
     * are substituted per recipient with escaped values.
     */
    private function slot(string $setting, string $defaultKey): string
    {
        $value = trim((string) $this->settings->get(self::PREFIX.$setting));

        return $value !== '' ? $value : $this->t($defaultKey);
    }

    private function t(string $key, array $params = []): string
    {
        return (string) $this->translator->trans('lcoy-retention-mail.mail.digest.'.$key, $params);
    }

    private function unsubscribeUrl(User $user): string
    {
        return $this->url->to('forum')->route('lcoy-retention-mail.unsubscribe')
            .'?'.$this->tokens->for($user->id, $this->type());
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}

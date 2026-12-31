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

namespace Lcoy\RetentionMail\Digest;

use Carbon\Carbon;
use Flarum\Locale\TranslatorInterface;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Collection;
use Lcoy\RetentionMail\Mail\MailPayload;
use Lcoy\RetentionMail\Mail\TemplateRenderer;

/**
 * 周报邮件渲染器：只负责把已查好的内容拼成 HTML / 纯文本 / 主题与退订链接。
 *
 * 与收件人无关的部分（主题、邮件骨架、活跃讨论与统计区块）按语言缓存，
 * 一次运行内同一语言只构建一次；收件人之间只有个性化区块（关注的主题、
 * 本周互动）需要重新拼装。内容查询留在 DigestCampaign / DigestContent，
 * 渲染细节集中在这里，避免活动类同时承担资格判定与版式维护。
 */
class DigestRenderer
{
    private const PREFIX = 'lcoy-retention-mail.digest.';

    /** @var array<string, string> 每语言的主题，不随收件人变化 */
    private array $subjectByLocale = [];

    /**
     * 每语言只构建一次的邮件骨架与全局区块：HTML 版的 head/tail 与
     * active/stats 片段，纯文本版的 prefix/suffix/activeLines/statsLines。
     *
     * @var array<string, array{
     *     head: string,
     *     tail: string,
     *     active: string,
     *     stats: string,
     *     prefix: string[],
     *     suffix: string[],
     *     activeLines: string[],
     *     statsLines: string[],
     * }>
     */
    private array $chromeByLocale = [];

    public function __construct(
        private readonly SettingsRepositoryInterface $settings,
        private readonly TranslatorInterface $translator,
        private readonly DigestContent $content,
        private readonly TemplateRenderer $placeholders,
    ) {
    }

    /**
     * 渲染一位收件人的周报。$data 为与收件人无关的区块（一次运行只查一次），
     * $personal 为因人而异的区块。
     *
     * @param array{
     *     sendPoint: Carbon,
     *     activeDiscussions: Collection<int, \Flarum\Discussion\Discussion>|null,
     *     stats: array{discussions: int, replies: int, members: int, activeUsers: int}|null,
     * } $data
     * @param array{
     *     followed: Collection<int, \Flarum\Discussion\Discussion>|null,
     *     interactions: array{likes: int, followers: int}|null,
     * } $personal
     */
    public function render(string $locale, array $data, array $personal, User $user, string $unsubscribeUrl): MailPayload
    {
        // 收件人按自己的语言收到周报，与核心通知邮件一致；同一语言连续
        // 发送时无需反复切换翻译器。
        $previous = $this->translator->getLocale();
        $switched = $previous !== $locale;

        if ($switched) {
            $this->translator->setLocale($locale);
        }

        try {
            $subject = $this->subjectFor($locale);
            $body = $this->buildBody($locale, $data, $personal);
            $text = $this->buildText($locale, $data, $personal);
        } finally {
            if ($switched) {
                $this->translator->setLocale($previous);
            }
        }

        $placeholders = $this->placeholders->placeholders($user, $unsubscribeUrl);

        return new MailPayload(
            $this->placeholders->renderText($subject, $placeholders),
            $this->placeholders->renderHtml($body, $placeholders),
            $this->placeholders->renderText($text, $placeholders),
            $placeholders['{unsubscribe_url}'],
        );
    }

    /**
     * 主题按语言缓存；正文因含个性化区块，改为每人构建。
     */
    private function subjectFor(string $locale): string
    {
        return $this->subjectByLocale[$locale] ??= $this->slot('subject', 'subject_default');
    }

    /**
     * 每封邮件只拼装因人而异的两块，其余片段来自 buildChrome() 的按语言缓存。
     *
     * @param array{
     *     sendPoint: Carbon,
     *     activeDiscussions: Collection<int, \Flarum\Discussion\Discussion>|null,
     *     stats: array{discussions: int, replies: int, members: int, activeUsers: int}|null,
     * } $data
     * @param array{
     *     followed: Collection<int, \Flarum\Discussion\Discussion>|null,
     *     interactions: array{likes: int, followers: int}|null,
     * } $personal
     */
    private function buildBody(string $locale, array $data, array $personal): string
    {
        $chrome = $this->chromeByLocale[$locale] ??= $this->buildChrome($locale, $data);

        $sections = '';

        if ($personal['followed'] !== null) {
            $sections .= $this->discussionSection(
                $this->t('section_followed_discussions'),
                $personal['followed'],
                $this->t('empty_followed')
            );
        }

        $sections .= $chrome['active'];

        if ($personal['interactions'] !== null) {
            $sections .= $this->interactionsSection($personal['interactions']);
        }

        return $chrome['head'].$sections.$chrome['stats'].$chrome['tail'];
    }

    /**
     * 每语言只构建一次：邮件骨架与与收件人无关的区块（活跃讨论、统计）。
     *
     * @param array{
     *     sendPoint: Carbon,
     *     activeDiscussions: Collection<int, \Flarum\Discussion\Discussion>|null,
     *     stats: array{discussions: int, replies: int, members: int, activeUsers: int}|null,
     * } $data
     * @return array{
     *     head: string,
     *     tail: string,
     *     active: string,
     *     stats: string,
     *     prefix: string[],
     *     suffix: string[],
     *     activeLines: string[],
     *     statsLines: string[],
     * }
     */
    private function buildChrome(string $locale, array $data): array
    {
        $lang = $this->escape(str_replace('_', '-', $locale));
        $range = $this->t('date_range', [
            'from' => $data['sendPoint']->copy()->subDays(7)->format($this->dateFormat()),
            'to' => $data['sendPoint']->format($this->dateFormat()),
        ]);
        $greeting = $this->escape($this->t('greeting'));
        $header = $this->escape($this->t('digest_header', ['range' => $range]));
        // 「为什么收到这封邮件」是群发邮件的规范要求，也让人更愿意相信它。
        $reason = $this->escape($this->t('footer_reason'));
        $intro = $this->slot('intro_html', 'intro_default');
        $footer = $this->slot('footer_html', 'footer_default');
        $visit = $this->escape($this->t('visit_link'));
        $unsubscribe = $this->escape($this->t('unsubscribe_link'));

        // 版式说明（面向邮件客户端，而非浏览器）：
        // - 全 table 布局：Outlook 用 Word 引擎，flex/grid 完全不支持；
        // - 样式全部内联：Gmail 与部分企业网关会剥离 <head> 里的 <style>；
        // - 600px 上限 + MSO 条件注释：Outlook 不认 max-width，靠注释给固定宽度；
        // - 不使用隐藏 preheader：display:none / 1px 隐藏文本容易被服务商内容审核
        //   判定为垃圾邮件，摘要直接放在可见的页眉与首段；
        // - 不引用任何外部图片/背景图：Outlook 不支持背景图，且外链图片默认被拦截；
        // - color-scheme 声明浅色：避免客户端自动反色把品牌色反转；
        // - 颜色全部来自 {theme_color} 占位符（站点主题色），不写死品牌色。
        $head = <<<HTML
        <!DOCTYPE html>
        <html lang="{$lang}">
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
                                {$intro}
                            </td>
                        </tr>
        HTML;

        $tail = <<<HTML
                        <tr>
                            <td style="padding:16px 30px 26px;font-size:15px;line-height:1.75;color:#333333;">
                                {$footer}
                            </td>
                        </tr>
                        <tr>
                            <td style="padding:0 30px 30px;">
                                <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;">
                                    <tr>
                                        <td style="background-color:{theme_color_contrast};border-radius:5px;">
                                            <a href="{forum_url}" style="display:inline-block;padding:12px 24px;font-size:15px;line-height:1.2;font-weight:600;color:#ffffff;text-decoration:none;">{$visit}</a>
                                        </td>
                                    </tr>
                                </table>
                            </td>
                        </tr>
                        <tr>
                            <td style="padding:18px 30px;border-top:1px solid #eceef1;font-size:12px;line-height:1.8;color:#6b7280;">
                                {$reason}<br>
                                <a href="{forum_url}" style="color:#6b7280;text-decoration:none;">{forum_url}</a> &middot;
                                <a href="{unsubscribe_url}" style="color:#6b7280;text-decoration:underline;">{$unsubscribe}</a>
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

        $activeHtml = $data['activeDiscussions'] !== null
            ? $this->discussionSection($this->t('section_active_discussions'), $data['activeDiscussions'], $this->t('empty_discussions'))
            : '';

        $statsHtml = $data['stats'] !== null ? $this->statsSection($data['stats']) : '';

        // 纯文本版同样拆成「每语言固定片段」与「因人而异片段」。
        $plain = static fn (string $html): string => trim((string) preg_replace('/\R{2,}/', "\n\n", html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8')));

        $prefix = [
            $this->t('digest_header', ['range' => $range]),
            '',
            $this->t('greeting'),
            '',
            $plain($intro),
            '',
        ];

        $activeLines = $data['activeDiscussions'] !== null
            ? $this->discussionLines($data['activeDiscussions'], $this->t('section_active_discussions'))
            : [];

        $counts = $data['stats'];
        $statsLines = $counts === null ? [] : [
            '',
            mb_strtoupper($this->t('section_stats')),
            '',
            sprintf(
                '%s %d | %s %d | %s %d | %s %d',
                $this->t('stat_discussions'), $counts['discussions'],
                $this->t('stat_replies'), $counts['replies'],
                $this->t('stat_members'), $counts['members'],
                $this->t('stat_active_users'), $counts['activeUsers']
            ),
        ];

        $footerText = $plain($footer);
        $suffix = [];

        if ($footerText !== '') {
            $suffix[] = '';
            $suffix[] = $footerText;
        }

        $suffix[] = '';
        $suffix[] = $this->t('footer_reason');
        $suffix[] = '{forum_url}';
        $suffix[] = $this->t('unsubscribe_link').': {unsubscribe_url}';

        return [
            'head' => $head,
            'tail' => $tail,
            'active' => $activeHtml,
            'stats' => $statsHtml,
            'prefix' => $prefix,
            'suffix' => $suffix,
            'activeLines' => $activeLines,
            'statsLines' => $statsLines,
        ];
    }

    /**
     * 社区统计：四个数字并排。
     *
     * @param array{discussions: int, replies: int, members: int, activeUsers: int} $stats
     */
    private function statsSection(array $stats): string
    {
        $trans = $this->t(...);

        $cell = static fn (int $value, string $label): string => sprintf(
            '<td align="center" width="25%%" style="padding:14px 0;">'.
                '<div style="font-size:20px;line-height:1.2;font-weight:700;color:#1a1a1a;">%s</div>'.
                '<div style="margin-top:4px;font-size:12px;line-height:1.4;color:#6b7280;">%s</div>'.
            '</td>',
            number_format($value),
            htmlspecialchars($label, ENT_QUOTES, 'UTF-8')
        );

        return $this->sectionFrame($trans('section_stats'), sprintf(
            '<table role="presentation" width="100%%" cellpadding="0" cellspacing="0" border="0" style="margin-top:10px;border-collapse:collapse;"><tr>%s<!--'."\n".'-->%s<!--'."\n".'-->%s<!--'."\n".'-->%s</tr></table>',
            $cell($stats['discussions'], $trans('stat_discussions')),
            $cell($stats['replies'], $trans('stat_replies')),
            $cell($stats['members'], $trans('stat_members')),
            $cell($stats['activeUsers'], $trans('stat_active_users'))
        ));
    }

    /**
     * @param array{
     *     sendPoint: Carbon,
     *     activeDiscussions: Collection<int, \Flarum\Discussion\Discussion>|null,
     *     stats: array{discussions: int, replies: int, members: int, activeUsers: int}|null,
     * } $data
     * @param array{
     *     followed: Collection<int, \Flarum\Discussion\Discussion>|null,
     *     interactions: array{likes: int, followers: int}|null,
     * } $personal
     */
    private function buildText(string $locale, array $data, array $personal): string
    {
        $chrome = $this->chromeByLocale[$locale] ??= $this->buildChrome($locale, $data);

        $lines = $chrome['prefix'];

        if ($personal['followed'] !== null) {
            $lines = [...$lines, ...$this->discussionLines(
                $personal['followed'],
                $this->t('section_followed_discussions'),
                $this->t('empty_followed')
            )];
        }

        $lines = [...$lines, ...$chrome['activeLines']];

        if ($personal['interactions'] !== null) {
            $lines[] = '';
            $lines[] = mb_strtoupper($this->t('section_interactions'));
            $lines[] = '';
            $lines[] = sprintf(
                '%s %d | %s %d',
                $this->t('stat_likes_received'), $personal['interactions']['likes'],
                $this->t('stat_new_followers'), $personal['interactions']['followers']
            );
        }

        $lines = [...$lines, ...$chrome['statsLines'], ...$chrome['suffix']];

        return implode("\n", $lines);
    }

    /**
     * Plain-text entries for one list of discussions (shared by sections).
     *
     * @param Collection<int, \Flarum\Discussion\Discussion> $discussions
     * @param string|null $emptyLabel 空列表时的提示语，默认复用通用文案
     * @return string[]
     */
    private function discussionLines(Collection $discussions, string $label, ?string $emptyLabel = null): array
    {
        if ($discussions->isEmpty()) {
            return ['', mb_strtoupper($label), '', '- '.($emptyLabel ?? $this->t('empty_discussions'))];
        }

        $trans = $this->t(...);
        $by = $trans('by');
        $deletedUser = $trans('deleted_user');

        $block = ['', mb_strtoupper($label), ''];

        foreach ($discussions as $discussion) {
            $block[] = sprintf(
                '- %s (%s %s, %s)',
                $discussion->title,
                $by,
                $discussion->user->display_name ?? $deletedUser,
                // comment_count includes the opening post; replies exclude it.
                $trans('reply_count', ['count' => max(0, (int) $discussion->comment_count - 1)])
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
        $by = htmlspecialchars($trans('by'), ENT_QUOTES, 'UTF-8');
        $deletedUser = $trans('deleted_user');

        $rows = '';

        /** @var \Flarum\Discussion\Discussion $discussion */
        foreach ($discussions as $discussion) {
            $author = $discussion->user->display_name ?? $deletedUser;

            $rows .= sprintf(
                '<tr><td style="padding:12px 0;border-bottom:1px solid #f2f3f5;">'.
                    '<a href="%s" style="color:{theme_color};font-size:16px;font-weight:500;line-height:1.45;text-decoration:none;">%s</a>'.
                    '<div style="margin-top:3px;font-size:13px;line-height:1.5;color:#6b7280;">%s %s &middot; %s</div>'.
                '</td></tr>'."\n",
                htmlspecialchars($this->content->discussionUrl($discussion), ENT_QUOTES, 'UTF-8'),
                htmlspecialchars((string) $discussion->title, ENT_QUOTES, 'UTF-8'),
                $by,
                htmlspecialchars((string) $author, ENT_QUOTES, 'UTF-8'),
                // comment_count includes the opening post; replies exclude it.
                htmlspecialchars($trans('reply_count', ['count' => max(0, (int) $discussion->comment_count - 1)]), ENT_QUOTES, 'UTF-8')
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

    /**
     * PHP date format for the digest range, taken from the locale so each
     * language can use its own convention (Y-m-d, d/m/Y, ...).
     */
    private function dateFormat(): string
    {
        $format = $this->t('date_format');

        // A missing key comes back as the key itself; fall back to ISO.
        return str_starts_with($format, 'lcoy-retention-mail.') || $format === '' ? 'Y-m-d' : $format;
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}

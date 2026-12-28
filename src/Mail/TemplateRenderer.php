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

namespace Lcoy\RetentionMail\Mail;

use Flarum\Http\UrlGenerator;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;

/**
 * Substitutes the supported placeholders ({username}, {forum_title},
 * {forum_url}, {login_url}, {unsubscribe_url}, {theme_color},
 * {theme_color_contrast}) inside admin-editable mail templates.
 *
 * Values are escaped where the output is HTML and left raw for subjects
 * (plain text). The templates themselves are admin-controlled HTML and are
 * trusted; only the substituted values go through escaping.
 */
class TemplateRenderer
{
    /** @var array{title: string, url: string, login: string, color: string, contrast: string}|null 单次运行内与收件人无关，缓存复用 */
    private ?array $forumValues = null;

    public function __construct(
        private readonly UrlGenerator $url,
        private readonly SettingsRepositoryInterface $settings,
    ) {
    }

    /**
     * The raw (unescaped) placeholder map for a recipient.
     *
     * @param string|null $unsubscribeUrl Signed per-campaign link; null when
     *        the caller does not want one advertised in this template.
     * @return array<string, string>
     */
    public function placeholders(User $user, ?string $unsubscribeUrl = null): array
    {
        $forum = $this->forumValues();

        $map = [
            '{username}' => $user->display_name,
            '{forum_title}' => $forum['title'],
            '{forum_url}' => $forum['url'],
            '{login_url}' => $forum['login'],
            // 站点的主题色：默认模板用它给链接上色，避免把某个硬编码的
            // 颜色强加给所有站点。十六进制值不含需转义的字符。
            '{theme_color}' => $forum['color'],
            // 同一主题色加深到「白字放上去仍清晰可读」的程度，专供实心
            // 按钮使用：浅色主题（如 #4a90d9）上直接放白字对比度不足。
            '{theme_color_contrast}' => $forum['contrast'],
        ];

        if ($unsubscribeUrl !== null) {
            $map['{unsubscribe_url}'] = $unsubscribeUrl;
        }

        return $map;
    }

    /**
     * 论坛标题、链接与主题色在一次运行内不变，逐封渲染时不必重复解析。
     *
     * @return array{title: string, url: string, login: string, color: string, contrast: string}
     */
    private function forumValues(): array
    {
        if ($this->forumValues !== null) {
            return $this->forumValues;
        }

        // 与 Flarum 后台「主题主色」保持一致；缺值时退回 Flarum 默认蓝。
        $color = $this->normaliseColor((string) $this->settings->get('theme_primary_color'));

        return $this->forumValues = [
            'title' => (string) $this->settings->get('forum_title'),
            'url' => (string) $this->url->to('forum')->base(),
            'login' => (string) $this->url->to('forum')->route('login'),
            'color' => $color,
            'contrast' => $this->ensureContrastAgainstWhite($color),
        ];
    }

    /**
     * 主题色会直接进入 style 属性，必须确保它是安全的十六进制色值：
     * 非法或缺失时返回 Flarum 的默认主色，绝不把任意字符串写进模板。
     */
    private function normaliseColor(string $value): string
    {
        $value = trim($value);

        if (preg_match('/^#[0-9a-fA-F]{6}$/', $value) === 1) {
            return $value;
        }

        // 三位简写展开成六位，否则后面的对比度计算读不到三个通道、会退回
        // 无关的固定蓝色作为按钮底色。
        if (preg_match('/^#([0-9a-fA-F])([0-9a-fA-F])([0-9a-fA-F])$/', $value, $matches) === 1) {
            return '#'.$matches[1].$matches[1].$matches[2].$matches[2].$matches[3].$matches[3];
        }

        return '#4D698E';
    }

    /**
     * 把颜色按比例压暗，直到白色文字放在它上面的对比度达到 4.5:1。
     *
     * 品牌色常常偏亮（例如 #4a90d9 上放白字只有 3.4:1），直接拿来做实心
     * 按钮会让文字发虚。这里只用于按钮底色，链接仍用原色保留品牌识别。
     */
    private function ensureContrastAgainstWhite(string $hex): string
    {
        $channels = sscanf($hex, '#%02x%02x%02x');

        if (! is_array($channels) || count($channels) !== 3) {
            return '#2d5f8f';
        }

        [$r, $g, $b] = array_map('intval', $channels);

        for ($factor = 1.0; $factor >= 0.2; $factor -= 0.05) {
            $candidate = sprintf(
                '#%02x%02x%02x',
                (int) round($r * $factor),
                (int) round($g * $factor),
                (int) round($b * $factor)
            );

            if ($this->contrastWithWhite($candidate) >= 4.5) {
                return $candidate;
            }
        }

        return '#000000';
    }

    private function contrastWithWhite(string $hex): float
    {
        $channels = sscanf($hex, '#%02x%02x%02x');

        if (! is_array($channels) || count($channels) !== 3) {
            return 0.0;
        }

        $linear = array_map(static function (int $value): float {
            $v = $value / 255;

            return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        }, array_map('intval', $channels));

        $luminance = 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];

        return 1.05 / ($luminance + 0.05);
    }

    /**
     * 主题与纯文本正文：占位符原样替换，不做 HTML 转义。
     */
    public function renderText(string $template, array $placeholders): string
    {
        return strtr($template, $placeholders);
    }

    /**
     * HTML bodies: every substituted value is escaped, so a display name or
     * a forum title carrying markup cannot break out of the template.
     */
    public function renderHtml(string $template, array $placeholders): string
    {
        return strtr($template, array_map(
            static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            $placeholders
        ));
    }
}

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

use Carbon\Carbon;
use Flarum\Settings\SettingsRepositoryInterface;
use Throwable;

/**
 * SMTP 发信保护：区分转瞬即逝的投递错误、永久性收件人错误，以及账号级
 * 故障（认证失败/账号被锁、服务商限流/拒收）。
 *
 * 账号级故障继续重试或继续给下一个收件人发信只会加深服务商风控，甚至让
 * 临时锁定变成长期封禁。因此一旦命中这类错误，这里记录一个全局冷却截止
 * 时间（存设置表，跨进程/跨重启生效）：
 *
 *   - 冷却期内所有发送入口直接跳过，不再连接 SMTP；
 *   - 连续被锁按次数指数升级（每次翻倍，封顶 24 小时）；
 *   - 冷却结束后第一封成功发出即清零计数，回到正常节奏；
 *   - 管理员确认修复后可用 `retention-mail:process --reset-cooldown` 立即解除。
 *
 * 设置键（不注册默认值，未触发时完全不存在）：
 *   lcoy-retention-mail.guard.cooldown_until  ISO8601 截止时间
 *   lcoy-retention-mail.guard.trips           连续触发次数
 *   lcoy-retention-mail.guard.reason          最近一次触发的类型
 */
class SmtpGuard
{
    public const KIND_AUTH = 'auth';
    public const KIND_RATE_LIMIT = 'rate_limit';
    public const KIND_PERMANENT = 'permanent';
    public const KIND_TRANSIENT = 'transient';
    public const KIND_DELIVERY = 'delivery';
    /** 扩展独立 SMTP 配置缺失/非法：修好配置前发信没有意义 */
    public const KIND_CONFIG = 'config';

    private const PREFIX = 'lcoy-retention-mail.guard.';
    private const KEY_COOLDOWN = self::PREFIX.'cooldown_until';
    private const KEY_TRIPS = self::PREFIX.'trips';
    private const KEY_REASON = self::PREFIX.'reason';

    /** 首次触发冷却的基础时长（分钟），按故障类型区分 */
    private const BASE_COOLDOWN_MINUTES = [
        self::KIND_AUTH => 120,
        self::KIND_RATE_LIMIT => 60,
        self::KIND_DELIVERY => 30,
        self::KIND_CONFIG => 60,
    ];

    private const MAX_COOLDOWN_MINUTES = 1440;

    /**
     * 账号被锁 / 认证失败 / 凭据错误的响应与文案（535、530 等 SMTP 码，
     * 以及常见服务商的中英文提示）。
     */
    private const AUTH_PATTERN = '/(?:authentication (?:failed|required|error)'
        .'|auth(?:entication)? fail'
        .'|login (?:fail(?:ed)?|denied|incorrect)'
        .'|invalid credentials|bad credentials|username and password'
        .'|password.*incorrect|authorization code|unrecognized authentication'
        .'|too many login'
        .'|account (?:is )?(?:locked|disabled|suspended|frozen)'
        .'|mailbox (?:is )?(?:locked|disabled|frozen)'
        .'|认证失败|登录失败|授权码|密码错误'
        .'|(?:账号|帐号|邮箱|账户)(?:已)?(?:被)?(?:锁定|冻结|禁用|停用|异常)'
        .'|\b(?:530|534|535|538)\b)/u';

    /**
     * 服务商限流 / 频率风控 / IP 或发信域被拦。
     *
     * 覆盖网易等常见的 454 反垃圾限流文案，例如：
     * "454 Transient reject by behaviour spamANTISPAM_BAT[...]: too frequently sending"
     */
    private const RATE_LIMIT_PATTERN = '/(?:too many|too frequent(?:ly)?|frequent(?:ly)? send'
        .'|rate[\s_-]?limit|throttl|frequency'
        .'|send(?:ing)? (?:limit|quota)|daily (?:limit|quota)|hourly (?:limit|quota)'
        .'|(?:limit|quota)[\s\w-]{0,20}exceed|exceed(?:ed|s)?[\s\w-]{0,20}(?:limit|quota)'
        .'|try again later'
        .'|temporar(?:y|ily)[\s\w-]{0,20}(?:reject|defer|block|rate|limit)'
        .'|transient[\s\w-]{0,20}(?:reject|defer|block|rate|limit)'
        .'|(?:ip|host|sender|account|address)[\s\w-]{0,15}blocked|blocked by'
        .'|blacklist|antispam|anti-spam|behaviou?r[\s_-]*spam|spam policy|reject(?:ed)?.*(?:spam|bulk)'
        .'|风控|限流|频率|频繁'
        .'|发送量.*(?:超|上限|限制)|超出.*(?:配额|上限|限制|频率)'
        .'|暂时拒绝.*(?:稍后|频繁)|请稍后重试)/u';

    /**
     * 收件人层面的永久失败：重试不会改变结果（不重试、也不触发全局冷却）。
     */
    private const PERMANENT_PATTERN = '/(?:user unknown|no such user|unknown user'
        .'|mailbox not found|mailbox unavailable'
        .'|recipient address rejected|address rejected|does not exist'
        .'|invalid recipient|recipient.*not found|account.*does not exist'
        .'|收件人.*(?:不存在|无效)|用户不存在|邮箱地址不存在|邮箱不存在'
        .'|\b(?:550|551|553|554)\b)/u';

    public function __construct(
        private readonly SettingsRepositoryInterface $settings,
    ) {
    }

    /**
     * 把传输层异常归类为处理方式之一。
     */
    public function classify(Throwable $error): string
    {
        return $this->classifyDetailed($error)['kind'];
    }

    /**
     * 归类异常并返回完整异常链摘要：一次遍历同时满足分类与错误展示，
     * 避免调用方分类后又重复拼接整个异常链。
     *
     * @return array{kind: string, detail: string}
     */
    public function classifyDetailed(Throwable $error): array
    {
        $detail = self::describe($error);

        if ($error instanceof MailConfigurationException) {
            return ['kind' => self::KIND_CONFIG, 'detail' => $detail];
        }

        if (preg_match(self::AUTH_PATTERN, $detail) === 1) {
            return ['kind' => self::KIND_AUTH, 'detail' => $detail];
        }

        if (preg_match(self::RATE_LIMIT_PATTERN, $detail) === 1) {
            return ['kind' => self::KIND_RATE_LIMIT, 'detail' => $detail];
        }

        if (preg_match(self::PERMANENT_PATTERN, $detail) === 1) {
            return ['kind' => self::KIND_PERMANENT, 'detail' => $detail];
        }

        return ['kind' => self::KIND_TRANSIENT, 'detail' => $detail];
    }

    /**
     * 当前是否处于全局冷却期；返回截止时间，未冷却返回 null。
     *
     * @phpstan-impure 读取共享设置表，调用间隔内可能被其他进程修改
     */
    public function cooldownUntil(): ?Carbon
    {
        $raw = $this->settings->get(self::KEY_COOLDOWN);

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        try {
            $until = Carbon::parse($raw);
        } catch (Throwable) {
            return null;
        }

        return $until->isFuture() ? $until : null;
    }

    /**
     * 当前保护状态快照，供后台状态面板展示。
     *
     * @return array{active: bool, reason: string, until: Carbon|null, trips: int}
     */
    public function status(): array
    {
        $until = $this->cooldownUntil();

        return [
            'active' => $until !== null,
            'reason' => $until !== null ? $this->lastReason() : '',
            'until' => $until,
            'trips' => (int) $this->settings->get(self::KEY_TRIPS, 0),
        ];
    }

    /**
     * 最近一次触发冷却的原因（KIND_AUTH / KIND_RATE_LIMIT / KIND_DELIVERY / KIND_CONFIG）。
     */
    public function lastReason(): string
    {
        $raw = $this->settings->get(self::KEY_REASON);

        return is_string($raw) ? $raw : '';
    }

    /**
     * 该故障类型是否属于账号级故障：需要立即触发全局冷却而不是继续重试。
     */
    public static function shouldTrip(string $kind): bool
    {
        return in_array($kind, [self::KIND_AUTH, self::KIND_RATE_LIMIT, self::KIND_CONFIG], true);
    }

    /**
     * 触发全局冷却：按故障类型取基础时长，连续触发按 2 的幂指数升级，
     * 封顶 24 小时。返回冷却截止时间。
     */
    public function trip(string $kind): Carbon
    {
        $trips = (int) $this->settings->get(self::KEY_TRIPS, 0) + 1;
        $base = self::BASE_COOLDOWN_MINUTES[$kind] ?? self::BASE_COOLDOWN_MINUTES[self::KIND_DELIVERY];
        $minutes = min(self::MAX_COOLDOWN_MINUTES, $base * (2 ** min($trips - 1, 4)));
        $until = Carbon::now()->addMinutes($minutes);

        $this->settings->set(self::KEY_COOLDOWN, $until->toIso8601String());
        $this->settings->set(self::KEY_TRIPS, (string) $trips);
        $this->settings->set(self::KEY_REASON, $kind);

        return $until;
    }

    /**
     * 成功送达一封后调用：若之前处于被锁/降级状态则清零计数，恢复正常节奏。
     * 常规运行下不产生任何设置写入。
     */
    public function recordSuccess(): void
    {
        $trips = (int) $this->settings->get(self::KEY_TRIPS, 0);
        $cooldown = $this->settings->get(self::KEY_COOLDOWN);

        // 从未触发过保护：常规发送路径不产生任何设置写入。
        if ($trips === 0 && ! is_string($cooldown)) {
            return;
        }

        $this->reset();
    }

    /**
     * 管理员手动解除冷却并清空升级计数。
     */
    public function reset(): void
    {
        $this->settings->delete(self::KEY_COOLDOWN);
        $this->settings->delete(self::KEY_TRIPS);
        $this->settings->delete(self::KEY_REASON);
    }

    /**
     * 完整异常链摘要（含底层 SMTP 响应），用于分类、日志与后台测试反馈。
     * Symfony Mailer 常把 SMTP 响应码包在内层异常里。
     */
    public static function describe(Throwable $error): string
    {
        $parts = [];
        $current = $error;

        for ($depth = 0; $current !== null && $depth < 10; $depth++) {
            $parts[] = $current->getMessage();
            $current = $current->getPrevious();
        }

        return implode(' | ', $parts);
    }
}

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
    /** 邮件内容被服务商内容审核判定为垃圾/违规并拒收（如 554 Reject by content spam） */
    public const KIND_CONTENT = 'content';
    public const KIND_PERMANENT = 'permanent';
    public const KIND_TRANSIENT = 'transient';
    public const KIND_DELIVERY = 'delivery';
    /** 扩展独立 SMTP 配置缺失/非法：修好配置前发信没有意义 */
    public const KIND_CONFIG = 'config';

    private const PREFIX = 'lcoy-retention-mail.guard.';
    private const KEY_COOLDOWN = self::PREFIX.'cooldown_until';
    private const KEY_TRIPS = self::PREFIX.'trips';
    private const KEY_REASON = self::PREFIX.'reason';

    /**
     * 首次触发冷却的基础时长（分钟），按故障类型区分。
     *
     * 限流/行为反垃圾通常不是分钟级窗口，而是服务商持续数小时的风控标记；
     * 1 小时就自动重试很容易在冷却结束后立刻再次命中并再次升级，所以限流
     * 从 4 小时起步，宁可慢一点也不要反复撞服务商的风控。
     */
    private const BASE_COOLDOWN_MINUTES = [
        self::KIND_AUTH => 120,
        self::KIND_RATE_LIMIT => 240,
        self::KIND_CONTENT => 60,
        self::KIND_DELIVERY => 30,
        self::KIND_CONFIG => 60,
    ];

    private const MAX_COOLDOWN_MINUTES = 1440;

    /** 命中这些故障类型时立即中止本轮并写入全局冷却 */
    private const TRIP_KINDS = [
        self::KIND_AUTH,
        self::KIND_RATE_LIMIT,
        self::KIND_CONTENT,
        self::KIND_CONFIG,
    ];

    /** SMTP 响应码：认证/账号被锁 */
    private const AUTH_CODES = [530, 534, 535, 538];
    /** SMTP 响应码：收件人层面的永久失败 */
    private const PERMANENT_CODES = [550, 551, 553];
    /** 554 是消息级“Transaction failed”，具体原因不明时按内容/策略拒收处理 */
    private const MESSAGE_REJECTION_CODES = [554];

    /**
     * 账号被锁 / 认证失败 / 凭据错误的文案（常见服务商的中英文提示）。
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
        .'|(?:账号|帐号|邮箱|账户)(?:已)?(?:被)?(?:锁定|冻结|禁用|停用|异常))/ui';

    /**
     * 发信配置/身份被拒：发件地址、域名或中继权限不被服务端允许，
     * 修好 SMTP 配置前继续换收件人发送没有意义。
     */
    private const CONFIG_PATTERN = '/(?:relay access denied|relay not permitted'
        .'|sender address rejected|sender.*(?:not allowed|not permitted|rejected)'
        .'|from address.*(?:not allowed|not permitted|rejected)'
        .'|domain.*not allowed|mail from.*rejected|not permitted to send'
        .'|发件人.*(?:拒绝|不允许|未授权)|中继.*(?:拒绝|不允许))/ui';

    /**
     * 服务商限流 / 频率风控 / IP 或发信域被拦。
     *
     * 覆盖网易等常见的 454 反垃圾限流文案，例如：
     * "454 Transient reject by behaviour spamANTISPAM_BAT[...]: too frequently sending"
     *
     * 注意：不能把通用的 "try again later" / "temporary reject" 算进限流，
     * 它们常见于 450/451 灰名单或临时故障，属于可重试的瞬时错误。
     */
    private const RATE_LIMIT_PATTERN = '/(?:too many|too frequent(?:ly)?|frequent(?:ly)? send'
        .'|rate[\s_-]?limit|throttl|frequency'
        .'|send(?:ing)? (?:limit|quota)|daily (?:limit|quota)|hourly (?:limit|quota)'
        .'|(?:limit|quota)[\s\w-]{0,20}exceed|exceed(?:ed|s)?[\s\w-]{0,20}(?:limit|quota)'
        .'|(?:ip|host|sender|account|address)[\s\w-]{0,15}blocked|blocked by'
        .'|blacklist|antispam|anti-spam|behaviou?r[\s_-]*spam|spam policy'
        .'|风控|限流|频率|频繁'
        .'|发送量.*(?:超|上限|限制)|超出.*(?:配额|上限|限制|频率)'
        .'|暂时拒绝.*(?:稍后|频繁)|请稍后重试)/ui';

    /**
     * 内容/策略拒收：正文、主题、模板或链接被服务商内容审核判定为垃圾邮件、
     * 违规内容或超过限制。
     *
     * 例如 "554 Reject by content spam"（阿里企业邮箱等内容审核）、
     * "554 DT:SPM"（网易反垃圾）、"550 Message rejected as spam"。
     * 同一封内容换个收件人仍会被拒，必须中止本轮并提示管理员修改模板，
     * 不能当作普通收件人失败逐个跳过，也不能与限流混淆。
     */
    private const CONTENT_PATTERN = '/(?:content[\s_-]*(?:spam|reject(?:ed)?|blocked|filter(?:ed)?|policy)'
        .'|spam[\s_-]*content'
        .'|reject(?:ed)?\s+(?:by|as|for|due to)\s+(?:content|spam|bulk|policy)'
        .'|(?:message|mail|email|body)[\s\w-]{0,20}(?:rejected|blocked|filtered)[\s\w-]{0,15}(?:spam|content|policy)'
        .'|policy[\s_-]*(?:reject(?:ed)?|filter(?:ed)?|block(?:ed)?)'
        .'|dt[\s:]*spm'
        .'|message (?:size|too (?:big|large))|size (?:limit|exceed)|exceed.*size'
        .'|(?:内容|正文|主题).{0,10}(?:垃圾|违规|敏感|拒收)'
        .'|垃圾邮件.{0,10}(?:拒收|拦截|退信)'
        .'|疑似垃圾邮件)/ui';

    /**
     * 收件人层面的永久失败文案：重试不会改变结果（不重试、也不触发全局冷却）。
     */
    private const PERMANENT_PATTERN = '/(?:user unknown|no such user|unknown user'
        .'|mailbox not found|mailbox unavailable'
        .'|recipient address rejected|address rejected|does not exist'
        .'|invalid recipient|recipient.*not found|account.*does not exist'
        .'|收件人.*(?:不存在|无效)|用户不存在|邮箱地址不存在|邮箱不存在)/ui';

    public function __construct(
        private readonly SettingsRepositoryInterface $settings,
    ) {
    }

    /**
     * 把传输层异常归类为处理方式之一，并返回完整异常链摘要：一次遍历
     * 同时满足分类与错误展示，避免调用方分类后又重复拼接整个异常链。
     *
     * @return array{kind: string, detail: string}
     */
    public function classifyDetailed(Throwable $error): array
    {
        $detail = self::describe($error);
        $kind = $this->classify($error, $detail);

        return ['kind' => $kind, 'detail' => $detail];
    }

    /**
     * 分类优先级：配置 → 认证 → 内容/策略拒收 → 限流 → 收件人永久失败
     * → 响应码兜底 → 瞬时错误。
     *
     * 内容拒收必须早于 550/554 的响应码兜底：它和收件人不存在是两类问题，
     * 前者换收件人也不会成功，后者只应跳过当前收件人。
     */
    private function classify(Throwable $error, string $detail): string
    {
        if ($error instanceof MailConfigurationException || preg_match(self::CONFIG_PATTERN, $detail) === 1) {
            return self::KIND_CONFIG;
        }

        $code = self::responseCode($detail);

        if (($code !== null && in_array($code, self::AUTH_CODES, true))
            || preg_match(self::AUTH_PATTERN, $detail) === 1) {
            return self::KIND_AUTH;
        }

        if (preg_match(self::CONTENT_PATTERN, $detail) === 1) {
            return self::KIND_CONTENT;
        }

        if (preg_match(self::RATE_LIMIT_PATTERN, $detail) === 1) {
            return self::KIND_RATE_LIMIT;
        }

        if (preg_match(self::PERMANENT_PATTERN, $detail) === 1) {
            return self::KIND_PERMANENT;
        }

        // 响应码兜底：没有命中具体文案时，按 SMTP 语义区分。
        // 550/551/553 是收件人层面的永久失败；554 是消息级拒收，
        // 无法判断具体原因时按内容/策略拒收保护账号，避免继续群发同一封邮件。
        if ($code !== null) {
            if (in_array($code, self::PERMANENT_CODES, true)) {
                return self::KIND_PERMANENT;
            }

            if (in_array($code, self::MESSAGE_REJECTION_CODES, true)) {
                return self::KIND_CONTENT;
            }
        }

        return self::KIND_TRANSIENT;
    }

    /**
     * 从异常链摘要中提取实际的 SMTP 响应码。
     *
     * Symfony Mailer 的典型文案是
     * "Expected response code \"250\" but got code \"554\", with message \"554 ...\""，
     * 必须优先取 "got code" 后面的实际响应码，而不是期望的 250。
     */
    private static function responseCode(string $detail): ?int
    {
        $patterns = [
            '/\bgot code\s*["\']?([45]\d{2})\b/i',
            '/\bwith message\s*["\']?\s*([45]\d{2})\b/i',
            '/(?:^|\|\s*)([45]\d{2})(?=[\s:.-]|$)/',
            '/\b([45]\d{2})\b/',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $detail, $matches) === 1) {
                return (int) $matches[1];
            }
        }

        return null;
    }

    /**
     * 统一整理后台展示与测试反馈的错误摘要：去首尾空白、空值回退到异常类名，
     * 并按固定长度截断，避免各控制器各自实现一遍。
     */
    public static function summarize(string $detail, string $fallback = '', int $limit = 500): string
    {
        $detail = trim($detail);
        $detail = $detail === '' ? trim($fallback) : $detail;

        if ($limit > 0 && mb_strlen($detail) > $limit) {
            $detail = mb_substr($detail, 0, $limit).'…';
        }

        return $detail;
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
     * 最近一次触发冷却的原因（KIND_AUTH / KIND_RATE_LIMIT / KIND_CONTENT / KIND_DELIVERY / KIND_CONFIG）。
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
        return in_array($kind, self::TRIP_KINDS, true);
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

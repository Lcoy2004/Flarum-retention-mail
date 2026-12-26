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
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Lcoy\RetentionMail\CampaignType;
use Lcoy\RetentionMail\Digest\DigestAnchor;
use Lcoy\RetentionMail\Digest\DigestContent;
use Lcoy\RetentionMail\Digest\DigestRenderer;
use Lcoy\RetentionMail\Mail\MailPayload;
use Lcoy\RetentionMail\Mail\UnsubscribeToken;
use Lcoy\RetentionMail\Model\RetentionSubscription;

/**
 * The weekly forum digest.
 *
 * Eligibility is anchored on the current weekly cut point (see DigestAnchor):
 * a subscriber is due when their last digest predates it and they were a
 * member by then. When the command runs is decided by Flarum's scheduler
 * (extend.php); this class answers "who is due" and gathers the content
 * blocks, while HTML/plain-text assembly is delegated to DigestRenderer.
 * The community-wide blocks (active discussions, statistics) are queried once
 * per run; the per-recipient blocks (followed discussions, interactions) make
 * the body different per mail.
 */
class DigestCampaign extends AbstractCampaign
{
    private const PREFIX = 'lcoy-retention-mail.digest.';

    /** @var string[]|null 本次运行内不变，避免逐封重复解析设置 */
    private ?array $enabledSections = null;

    private ?int $maxDiscussions = null;

    /** 本次运行内不变，避免逐封复查时重复解析默认订阅设置 */
    private ?bool $defaultOptIn = null;

    /** 本次运行固定的周切点：资格查询与正文内容必须用同一个（见 sendPoint()） */
    private ?Carbon $sendPoint = null;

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
        SettingsRepositoryInterface $settings,
        UnsubscribeToken $tokens,
        UrlGenerator $url,
        private readonly DigestRenderer $renderer,
        private readonly DigestContent $content,
        private readonly DigestAnchor $anchor,
    ) {
        parent::__construct($settings, $tokens, $url);
    }

    public function type(): CampaignType
    {
        return CampaignType::Digest;
    }

    public function isPending(): bool
    {
        if (! $this->isEnabled()) {
            return false;
        }

        return $this->query()->exists();
    }

    public function isEnabled(): bool
    {
        return (bool) $this->settings->get(self::PREFIX.'enabled');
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
        $global = $this->sectionData();
        $personal = $this->personalData($user, $global['sendPoint']);

        return $this->renderer->render(
            $this->localeFor($user),
            $global,
            $personal,
            $user,
            $this->unsubscribeUrl($user)
        );
    }

    public function shouldStillReceive(User $user): bool
    {
        if (! $this->isEnabled()) {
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
                ? $this->defaultOptIn()
                : (bool) $explicit;
        }

        $subscription = RetentionSubscription::for($user->id);

        if ($subscription === null) {
            return $this->defaultOptIn();
        }

        return $subscription->digest_enabled ?? $this->defaultOptIn();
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
        // 直接读原始存储的偏好：只统计用户明确保存过的通知邮箱开关，
        // 既有开有关时（任一为真）不算退订；全部为假且至少存过一个才算。
        $stored = json_decode((string) $user->getRawOriginal('preferences'), true);

        if (! is_array($stored)) {
            return false;
        }

        $explicit = false;

        foreach ($stored as $key => $value) {
            $key = (string) $key;

            if (! str_starts_with($key, 'notify_') || ! str_ends_with($key, '_email')) {
                continue;
            }

            if ((bool) $value) {
                return false;
            }

            $explicit = true;
        }

        return $explicit;
    }

    public function recordSent(User $user): void
    {
        RetentionSubscription::markDigestSent($user->id, Carbon::now());
    }

    /**
     * 本次运行（一个活动实例的生命周期）固定使用的周切点。
     *
     * 限流分批时同一实例会多次取收件人；若每次都重算切点，运行跨过周切点
     * 之后，刚发过的人会因为 last_digest_sent_at < 新切点被同一轮再次选中，
     * 而正文仍是第一次查询的内容。固定切点后一轮运行的语义保持一致；
     * 下一次运行会解析新的实例，自然采用新一周的切点。
     */
    private function sendPoint(): Carbon
    {
        return $this->sendPoint ??= $this->anchor->sendPoint();
    }

    /**
     * Subscribers for the current send point: digest on (explicitly, or by
     * default when they never chose), not unsubscribed, not yet served this
     * week, and already a member when the week's digest was cut.
     */
    protected function query(): Builder
    {
        $sendPoint = $this->sendPoint();
        $defaultOptIn = $this->defaultOptIn();

        return User::query()
            ->select('users.*')
            ->addSelect('s.digest_enabled as subscription_digest_enabled')
            ->where('is_email_confirmed', true)
            // 邮箱为空（异常数据或被匿名化的账户）无法投递，不纳入收件人；
            // MySQL 中 NULL <> '' 为假，空值与 NULL 一并排除。
            ->where('users.email', '<>', '')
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

        $sendPoint = $this->sendPoint();
        $enabled = $this->enabledSections();
        $max = $this->maxDiscussions();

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
     * 关闭的区块为 null（不渲染），启用但为空时渲染空态文案。$sendPoint 由
     * 调用方传入本次运行缓存的切点，确保个性化区块与全局区块属于同一周——
     * 运行跨过周切点时，两边不会各算各的。
     *
     * @return array{
     *     followed: Collection<int, \Flarum\Discussion\Discussion>|null,
     *     interactions: array{likes: int, followers: int}|null,
     * }
     */
    private function personalData(User $user, Carbon $sendPoint): array
    {
        $enabled = $this->enabledSections();
        $max = $this->maxDiscussions();

        return [
            'followed' => in_array(DigestContent::SECTION_FOLLOWED, $enabled, true)
                ? $this->content->followedDiscussions($user, $sendPoint, $max)
                : null,
            'interactions' => in_array(DigestContent::SECTION_INTERACTIONS, $enabled, true)
                ? $this->content->interactions($user, $sendPoint)
                : null,
        ];
    }

    /**
     * @return string[]
     */
    private function enabledSections(): array
    {
        return $this->enabledSections ??= $this->content->enabledSections();
    }

    private function maxDiscussions(): int
    {
        return $this->maxDiscussions ??= max(1, (int) $this->settings->get(self::PREFIX.'max_discussions', 8));
    }

    private function defaultOptIn(): bool
    {
        return $this->defaultOptIn ??= (bool) $this->settings->get(self::PREFIX.'default_opt_in');
    }
}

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
use Flarum\Discussion\Discussion;
use Flarum\Http\SlugManager;
use Flarum\Http\UrlGenerator;
use Flarum\Post\Post;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\Guest;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

/**
 * Assembles the digest's content blocks for one send point.
 *
 * Blocks come in two flavours. The community-wide ones (active discussions,
 * statistics) are scoped to what a guest may see, so anything permission-
 * gated (hidden discussions, private tags) stays out of them. The per-recipient
 * ones (followed discussions, interactions) are scoped to what that recipient
 * may see, since they are rendered per mail. The covered window is
 * [sendPoint - 7 days, sendPoint], anchored on the send point (not "now")
 * so every recipient of the week gets the same window even when delivery
 * spills across days under rate limiting.
 */
class DigestContent
{
    public const SECTION_FOLLOWED = 'followed_discussions';
    public const SECTION_ACTIVE = 'active_discussions';
    public const SECTION_INTERACTIONS = 'interactions';
    public const SECTION_STATS = 'stats';

    public const SECTIONS = [
        self::SECTION_FOLLOWED,
        self::SECTION_ACTIVE,
        self::SECTION_INTERACTIONS,
        self::SECTION_STATS,
    ];

    /**
     * 旧版本（新讨论 / 新成员）的区块键 → 新键。
     *
     * 站点数据库里可能已经保存了旧的启用项；改名后如果不做映射，这些
     * 站点会突然一个区块都不剩。按位映射保持管理员原本的选择。
     */
    private const LEGACY_SECTIONS = [
        'new_discussions' => self::SECTION_FOLLOWED,
        'new_members' => self::SECTION_INTERACTIONS,
    ];

    private ?Guest $guest = null;

    public function __construct(
        private readonly SettingsRepositoryInterface $settings,
        private readonly UrlGenerator $url,
        private readonly SlugManager $slugs,
        private readonly ConnectionInterface $db,
    ) {
    }

    /**
     * @return array<string> ids of the enabled sections
     */
    public function enabledSections(): array
    {
        $raw = json_decode((string) $this->settings->get('lcoy-retention-mail.digest.sections'), true);

        // No stored value / invalid JSON means "use all"; an explicit empty
        // array means the admin deselected every block and is honoured.
        if (! is_array($raw)) {
            return self::SECTIONS;
        }

        // 旧键先映射到新键，再与当前支持的范围取交集。
        $requested = array_map(
            static fn ($key): string => self::LEGACY_SECTIONS[(string) $key] ?? (string) $key,
            $raw
        );

        return array_values(array_unique(array_intersect(self::SECTIONS, $requested)));
    }

    /**
     * 收件人「关注」的讨论中，本周有新回复的那些。
     *
     * 与其它区块不同，这一块的答案因人而异：可见性按收件人本人判定，
     * 而不是游客——他既然关注了这些讨论，就应当在自己的邮件里看到。
     *
     * @return EloquentCollection<int, Discussion>
     */
    public function followedDiscussions(User $user, Carbon $sendPoint, int $limit): EloquentCollection
    {
        [$start, $end] = $this->window($sendPoint);

        /** @var EloquentCollection<int, Discussion> $discussions */
        $discussions = Discussion::query()
            ->whereVisibleTo($user)
            ->with('user')
            ->whereIn('id', function ($query) use ($user): void {
                $query
                    ->select('discussion_id')
                    ->from('discussion_user')
                    ->where('user_id', $user->id)
                    ->where('subscription', 'follow');
            })
            ->whereBetween('last_posted_at', [$start, $end])
            ->orderByDesc('last_posted_at')
            ->limit($limit)
            ->get();

        return $discussions;
    }

    /**
     * Recently-bumped discussions.
     *
     * @return EloquentCollection<int, Discussion>
     */
    public function activeDiscussions(Carbon $sendPoint, int $limit): EloquentCollection
    {
        [$start, $end] = $this->window($sendPoint);

        /** @var EloquentCollection<int, Discussion> $discussions */
        $discussions = Discussion::query()
            ->whereVisibleTo($this->guest())
            ->with('user')
            ->whereBetween('last_posted_at', [$start, $end])
            ->orderByDesc('last_posted_at')
            ->limit($limit)
            ->get();

        return $discussions;
    }

    /**
     * 本周收到的赞与新增关注者数量（只统计本周窗口，与周报口径一致）。
     *
     * @return array{likes: int, followers: int}
     */
    public function interactions(User $user, Carbon $sendPoint): array
    {
        [$start, $end] = $this->window($sendPoint);

        // 两项统计合并成一条 SQL（两个单行子查询交叉连接）：周报逐人渲染时
        // 每封信少一次数据库往返，两个数字仍在同一快照里读取。
        $likes = $this->db->table('post_likes')
            ->selectRaw('COUNT(*) AS aggregate')
            ->whereIn('post_id', function ($query) use ($user): void {
                $query->select('id')->from('posts')->where('user_id', $user->id);
            })
            ->whereBetween('created_at', [$start, $end]);

        $followers = $this->db->table('user_followers')
            ->selectRaw('COUNT(*) AS aggregate')
            ->where('followed_user_id', $user->id)
            ->whereBetween('created_at', [$start, $end]);

        $combined = $this->db->table('post_likes')
            ->fromSub($likes, 'likes')
            ->crossJoinSub($followers, 'followers')
            ->select('likes.aggregate AS likes', 'followers.aggregate AS followers');

        $row = (array) ($this->db->selectOne($combined->toSql(), $combined->getBindings()) ?? []);

        return [
            'likes' => (int) ($row['likes'] ?? 0),
            'followers' => (int) ($row['followers'] ?? 0),
        ];
    }

    /**
     * The four headline numbers. Replies and active users are counted only
     * within discussions a guest may see, so private activity never leaks as
     * a statistic.
     *
     * @return array{discussions: int, replies: int, members: int, activeUsers: int}
     */
    public function stats(Carbon $sendPoint): array
    {
        [$start, $end] = $this->window($sendPoint);

        // 四个统计数字来自三张表，合并成一条 SQL（三个单行子查询交叉连接），
        // 一次运行只往返数据库一次。
        // 隐藏帖不计入：被隐藏的内容既不算活跃，其作者也不算活跃用户。
        // 「回复」不含开帖（number=1）——与列表区块的 comment_count-1 语义
        // 一致；「活跃用户」仍计入开帖作者：发起讨论同样是活跃行为。
        $posts = Post::query()
            ->where('type', 'comment')
            ->whereNull('hidden_at')
            ->whereBetween('created_at', [$start, $end])
            ->whereIn('discussion_id', Discussion::query()->whereVisibleTo($this->guest())->select('id'))
            ->selectRaw('SUM(CASE WHEN number > 1 THEN 1 ELSE 0 END) AS reply_count, COUNT(DISTINCT user_id) AS active_user_count')
            ->toBase();

        $discussions = Discussion::query()
            ->whereVisibleTo($this->guest())
            ->whereBetween('created_at', [$start, $end])
            ->selectRaw('COUNT(*) AS aggregate')
            ->toBase();

        $members = User::query()
            ->where('is_email_confirmed', true)
            ->whereBetween('joined_at', [$start, $end])
            ->selectRaw('COUNT(*) AS aggregate')
            ->toBase();

        $combined = $this->db->table('posts')
            ->fromSub($discussions, 'discussions')
            ->crossJoinSub($members, 'members')
            ->crossJoinSub($posts, 'posts')
            ->select(
                'discussions.aggregate AS discussions',
                'posts.reply_count AS replies',
                'members.aggregate AS members',
                'posts.active_user_count AS activeUsers'
            );

        $row = (array) ($this->db->selectOne($combined->toSql(), $combined->getBindings()) ?? []);

        return [
            'discussions' => (int) ($row['discussions'] ?? 0),
            'replies' => (int) ($row['replies'] ?? 0),
            'members' => (int) ($row['members'] ?? 0),
            'activeUsers' => (int) ($row['activeUsers'] ?? 0),
        ];
    }

    public function discussionUrl(Discussion $discussion): string
    {
        return (string) $this->url->to('forum')->route('discussion', [
            'id' => $this->slugs->forResource(Discussion::class)->toSlug($discussion),
        ]);
    }

    private function guest(): Guest
    {
        return $this->guest ??= new Guest();
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function window(Carbon $sendPoint): array
    {
        return [$sendPoint->copy()->subDays(7), $sendPoint->copy()];
    }
}

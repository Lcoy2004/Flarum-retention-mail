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

use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Lcoy\RetentionMail\CampaignType;

/**
 * Signed, stateless unsubscribe tokens: `u=userId&c=campaign&x=expires&s=hmac`.
 *
 * Why HMAC instead of a database row per email (the approach core uses for
 * notification tokens): the token only needs to identify "this user, this
 * campaign", which the signature already proves, and win-back/digest volumes
 * would otherwise add one row per sent email on top of the send log. The
 * signing secret lives in the settings table and is created on first use.
 */
class UnsubscribeToken
{
    private const SECRET_SETTING = 'lcoy-retention-mail.hmac_secret';

    /** How long links embedded in emails stay valid. Generous on purpose: the
     *  link has to work for as long as the mail may sit unread in an inbox. */
    private const LIFETIME_SECONDS = 2 * 365 * 86400;

    private const LOCK_KEY = 'lcoy-retention-mail:secret-init';

    /** Resolved once per process: the secret never changes after creation. */
    private ?string $cachedSecret = null;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly CacheRepository $cache,
        private readonly SettingsRepositoryInterface $settings,
    ) {
    }

    /**
     * The query-string fragment for a user + campaign, ready to append to the
     * unsubscribe URL.
     */
    public function for(int $userId, CampaignType $campaign): string
    {
        $expires = time() + self::LIFETIME_SECONDS;

        return http_build_query([
            'u' => $userId,
            'c' => $campaign->value,
            'x' => $expires,
            's' => $this->signature($userId, $campaign, $expires),
        ]);
    }

    /**
     * Constant-time verification of a token pulled from a query string.
     * Returns the campaign it belongs to, or null when invalid/expired — so
     * callers do not have to parse the campaign value a second time.
     */
    public function verify(int $userId, string $campaign, int $expires, string $signature): ?CampaignType
    {
        $type = CampaignType::tryFrom($campaign);

        if ($type === null || $expires < time()) {
            return null;
        }

        return hash_equals($this->signature($userId, $type, $expires), $signature) ? $type : null;
    }

    /**
     * 从查询串/表单参数中提取令牌四元组（u/c/x/s）。
     *
     * 参数可由任意客户端构造：值为数组时不能直接转字符串（会产生
     * Array to string conversion 警告），统一按"无效参数"处理。
     *
     * @param array<string, mixed> $params
     * @return array{0: int, 1: string, 2: int, 3: string}
     */
    public function parse(array $params): array
    {
        $text = static fn (mixed $value): string => is_scalar($value) ? (string) $value : '';

        return [
            (int) $text($params['u'] ?? 0),
            $text($params['c'] ?? ''),
            (int) $text($params['x'] ?? 0),
            $text($params['s'] ?? ''),
        ];
    }

    private function signature(int $userId, CampaignType $campaign, int $expires): string
    {
        return hash_hmac('sha256', $userId.'|'.$campaign->value.'|'.$expires, $this->secret());
    }

    /**
     * The per-installation signing secret, created on first use.
     *
     * The settings repository is process-cached, so a worker whose cache was
     * primed before the secret existed would keep seeing null and generate a
     * competing secret — every read therefore goes straight to the table,
     * and generation happens under a cache lock where the store supports one.
     */
    private function secret(): string
    {
        if ($this->cachedSecret !== null) {
            return $this->cachedSecret;
        }

        $secret = $this->readSecret();

        if ($secret !== null) {
            return $this->cachedSecret = $secret;
        }

        $store = $this->cache->getStore();

        if ($store instanceof LockProvider) {
            $lock = $store->lock(self::LOCK_KEY, 30);

            // Waiting out a concurrent initialiser is the common case when
            // the first emails fan out across several queue workers.
            $lock->block(10);

            try {
                return $this->cachedSecret = $this->initialiseSecret();
            } finally {
                $lock->release();
            }
        }

        return $this->cachedSecret = $this->initialiseSecret();
    }

    private function initialiseSecret(): string
    {
        // The lock only serialises when the cache store supports it; the
        // settings repository's upsert makes the write itself safe either
        // way (last writer wins on a race, and this happens once per
        // install), and keeps the process-level cache in step with the
        // table for anything else reading this key through the repository.
        $secret = $this->readSecret();

        if ($secret === null) {
            $secret = Str::random(64);

            $this->settings->set(self::SECRET_SETTING, $secret);
        }

        return $secret;
    }

    private function readSecret(): ?string
    {
        $value = $this->db->table('settings')->where('key', self::SECRET_SETTING)->value('value');

        return is_string($value) && $value !== '' ? $value : null;
    }
}

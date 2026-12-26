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
use Flarum\Settings\SettingsRepositoryInterface;

/**
 * The weekly cut point the digest is anchored on: the most recent
 * occurrence of the configured weekday + hour that is not in the future.
 *
 * This is *eligibility bookkeeping*, not a scheduler — when the command
 * runs is decided entirely by Flarum's built-in scheduler (see extend.php);
 * the anchor decides *who* is due and *which week's* content they receive:
 *
 * - A subscriber is due when their last digest predates the anchor and
 *   they were a member by then.
 * - All sends of one week draw the same content, because the section
 *   window is computed from the anchor rather than from "now" — delivery
 *   spilling across several scheduler ticks still produces one consistent
 *   digest.
 *
 * Because the anchor is recomputed from the settings on every run, an
 * admin changing send_day or send_hour applies on the very next run —
 * no cron edits, no re-registration.
 */
class DigestAnchor
{
    private const PREFIX = 'lcoy-retention-mail.digest.';

    public function __construct(
        private readonly SettingsRepositoryInterface $settings,
    ) {
    }

    public function sendPoint(?Carbon $now = null): Carbon
    {
        $now ??= Carbon::now();

        $day = (int) $this->settings->get(self::PREFIX.'send_day', 1);
        $hour = (int) $this->settings->get(self::PREFIX.'send_hour', 9);

        // Clamp rather than trust the stored numbers: an out-of-range value
        // would otherwise make dayOfWeek arithmetic wrap arbitrarily.
        $day = max(0, min(6, $day));
        $hour = max(0, min(23, $hour));

        $sendPoint = $now->copy()->setTime($hour, 0, 0);
        $sendPoint->subDays(($now->dayOfWeek - $day + 7) % 7);

        if ($sendPoint->greaterThan($now)) {
            $sendPoint->subDays(7);
        }

        return $sendPoint;
    }

    /**
     * 下一次周切点，供后台展示「预计下次发送时间」。
     */
    public function nextSendPoint(?Carbon $now = null): Carbon
    {
        return $this->sendPoint($now)->addWeek();
    }
}

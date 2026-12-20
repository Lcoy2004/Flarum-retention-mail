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

/**
 * A fully rendered email, ready for the mailer.
 *
 * The plain-text alternative is produced alongside the HTML rather than
 * derived by stripping tags, so links survive in clients that prefer text.
 */
final class MailPayload
{
    public function __construct(
        public readonly string $subject,
        public readonly string $html,
        public readonly string $text,
        public readonly string $unsubscribeUrl,
    ) {
    }
}

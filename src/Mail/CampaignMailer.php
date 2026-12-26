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

use Flarum\User\User;
use Illuminate\Mail\Message;
use Illuminate\Support\HtmlString;

/**
 * Delivers a rendered campaign email through the extension's mailer.
 *
 * Which transport is used depends on the dedicated SMTP switch (see
 * MailerFactory): either Flarum's own mailer or an independent SMTP account
 * configured just for retention mail. Both the HTML and the plain-text bodies
 * are handed over as HtmlString values: the mailer's `mail_format` setting
 * then drops either part exactly like core's notification mails (a plain
 * string would be mistaken for a view name).
 */
class CampaignMailer
{
    public function __construct(
        private readonly MailerFactory $mailers,
    ) {
    }

    /**
     * @throws \Throwable when the transport rejects the message — the
     *         executor's job is to log the failure and carry on.
     */
    public function send(User $user, MailPayload $payload): void
    {
        $this->mailers->mailer()->send(
            [
                'html' => new HtmlString($payload->html),
                'text' => new HtmlString($payload->text),
            ],
            // Flarum's MutateEmail listener turns `unsubscribeLink` into the
            // List-Unsubscribe header on the outgoing message; the remaining
            // keys give its failure logging a recipient to point at.
            [
                'unsubscribeLink' => $payload->unsubscribeUrl,
                'userEmail' => $user->email,
                'username' => $user->display_name,
            ],
            function (Message $message) use ($user, $payload): void {
                $message->to($user->email, $user->display_name);
                $message->subject($payload->subject);

                // RFC 8058: lets mail clients unsubscribe with a single POST
                // to the List-Unsubscribe URL instead of opening it. The POST
                // endpoint authenticates via the token's HMAC signature.
                $message->getSymfonyMessage()->getHeaders()
                    ->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
            }
        );
    }
}

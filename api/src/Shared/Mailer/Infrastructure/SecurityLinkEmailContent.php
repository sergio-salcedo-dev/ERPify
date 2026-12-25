<?php

declare(strict_types=1);

namespace Erpify\Shared\Mailer\Infrastructure;

use Erpify\Shared\Mailer\Application\MailPhrase;

/**
 * The copy that varies between one "single bulletproof link" security email and another (invitation, password
 * reset, …). The scaffold that renders it is shared in {@see SecurityLinkMailer}; only these phrases differ.
 *
 * The phrases hold no markup and the renderer escapes each one. The link is assembled from `path` and the token by
 * the renderer, the same in every language.
 */
final readonly class SecurityLinkEmailContent
{
    /**
     * @param MailPhrase  $instruction introduces the link in the plain-text body, which has no button
     * @param MailPhrase  $detail      introduces the button in the HTML body
     * @param ?MailPhrase $consequence what following the link does, said after it in the plain-text body
     */
    public function __construct(
        public string $path,
        public MailPhrase $subject,
        public MailPhrase $lead,
        public MailPhrase $instruction,
        public MailPhrase $detail,
        public MailPhrase $action,
        public MailPhrase $ignore,
        public ?MailPhrase $consequence = null,
    ) {
    }
}

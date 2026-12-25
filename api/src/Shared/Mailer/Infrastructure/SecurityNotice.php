<?php

declare(strict_types=1);

namespace Erpify\Shared\Mailer\Infrastructure;

use Erpify\Shared\Mailer\Application\MailPhrase;

/**
 * The copy of one linkless security notice: what happened, what the reader does about it, and whom to contact.
 * {@see SecurityNoticeMailer} renders it.
 */
final readonly class SecurityNotice
{
    /**
     * @param list<MailPhrase> $facts    the first paragraph, one sentence or more
     * @param ?MailPhrase      $guidance the steps the reader takes on their own, when there are any
     * @param ?MailPhrase      $emphasis the part of `$guidance` printed in bold, word for word
     */
    public function __construct(
        public MailPhrase $subject,
        public array $facts,
        public MailPhrase $contact,
        public ?MailPhrase $guidance = null,
        public ?MailPhrase $emphasis = null,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Shared\Mailer\Application;

/**
 * Outbound port: send a notification to one person, in the language they chose.
 *
 * Handlers depend on this interface, not on a concrete formatter.
 */
interface NotificationMailer
{
    /**
     * @param list<NotificationField> $fields
     * @param string|null             $correlationLabel When set (e.g. event name), implementations may show it on a
     *                                                  line of its own.
     *
     * @throws MailboxRefused when only this mailbox is at fault, so the next one is worth trying
     */
    public function send(
        NotificationRecipient $recipient,
        MailPhrase $subject,
        array $fields,
        ?string $correlationLabel = null,
    ): void;
}

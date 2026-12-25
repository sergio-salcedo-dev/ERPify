<?php

declare(strict_types=1);

namespace Erpify\Shared\Mailer\Application;

use SensitiveParameter;

/**
 * Outbound port: send an operational notification to a mailbox that belongs to no account, in the installation's
 * language.
 *
 * Handlers depend on this interface, not on a concrete formatter.
 */
interface NotificationMailer
{
    /**
     * @param list<NotificationField> $fields
     * @param string|null             $correlationLabel When set (e.g. event name), implementations may show it on a
     *                                                  line of its own.
     */
    public function send(
        #[SensitiveParameter]
        string $to,
        MailPhrase $subject,
        array $fields,
        ?string $correlationLabel = null,
    ): void;
}

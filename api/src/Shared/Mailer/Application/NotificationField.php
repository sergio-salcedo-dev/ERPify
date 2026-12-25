<?php

declare(strict_types=1);

namespace Erpify\Shared\Mailer\Application;

use DateTimeImmutable;

/**
 * One labelled line of a notification. A date is handed over as a date, so whoever prints it writes it in the
 * language of the mail.
 */
final readonly class NotificationField
{
    public function __construct(
        public MailPhrase $label,
        public DateTimeImmutable|string $value,
    ) {
    }
}

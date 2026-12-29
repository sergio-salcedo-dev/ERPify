<?php

declare(strict_types=1);

namespace Erpify\Shared\Mailer\Application;

/**
 * One thing the administrators of an organization are told by mail.
 *
 * `id` and `handler` are the pair that makes it one: a second delivery of the same pair sends nothing.
 */
final readonly class AdministratorNotice
{
    /**
     * @param string                  $id     a UUID: the event told about, or the row when each row is told about once
     * @param list<NotificationField> $fields
     * @param string                  $event  the name of what happened, printed on a line of its own and logged
     */
    public function __construct(
        public string $id,
        public string $handler,
        public string $organizationId,
        public string $event,
        public MailPhrase $subject,
        public array $fields,
    ) {
    }
}

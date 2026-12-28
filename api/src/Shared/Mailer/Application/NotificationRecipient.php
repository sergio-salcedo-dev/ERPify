<?php

declare(strict_types=1);

namespace Erpify\Shared\Mailer\Application;

use SensitiveParameter;

/**
 * A person a notification goes to: the mailbox, and the id their language is looked up by.
 */
final readonly class NotificationRecipient
{
    public function __construct(
        public string $userId,
        #[SensitiveParameter]
        public string $email,
    ) {
    }
}

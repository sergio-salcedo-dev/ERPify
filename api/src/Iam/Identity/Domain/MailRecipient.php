<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain;

use SensitiveParameter;

/**
 * Who a mail about an identity goes to: the address it is delivered to, and the identity whose own language words it.
 * The two travel together so a caller cannot pair one person's address with another's language.
 */
final readonly class MailRecipient
{
    public function __construct(
        public string $userId,
        #[SensitiveParameter]
        public string $email,
    ) {
    }
}

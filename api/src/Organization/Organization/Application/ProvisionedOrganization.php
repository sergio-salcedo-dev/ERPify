<?php

declare(strict_types=1);

namespace Erpify\Organization\Organization\Application;

/**
 * An organization that now exists, and what became of the invitation of its first administrator.
 *
 * `$mailerAccepted` false proves that the person will not get the link; true proves only that the mailer took it.
 */
final readonly class ProvisionedOrganization
{
    /**
     * @param string|null $invitationId `null` when it was created without an administrator
     *
     * @SuppressWarnings("PHPMD.BooleanArgumentFlag") one named fact about the mail, which there is none of by default
     */
    public function __construct(
        public string $id,
        public string $name,
        public ?string $invitationId = null,
        public bool $mailerAccepted = false,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Organization;

use Erpify\Organization\Organization\Application\FirstAdministrator;
use Erpify\Organization\Organization\Application\FirstAdministratorInvitation;
use Override;

/**
 * Invites the first administrator for real, and hands nothing to the mailer.
 *
 * @internal
 */
final readonly class AdministratorWhoseMailFails implements FirstAdministrator
{
    public function __construct(private FirstAdministrator $inner)
    {
    }

    #[Override]
    public function invite(string $address): FirstAdministratorInvitation
    {
        $written = $this->inner->invite($address);

        return new FirstAdministratorInvitation($written->id, static fn (): bool => false);
    }
}

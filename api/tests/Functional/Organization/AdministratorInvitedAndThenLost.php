<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Organization;

use Closure;
use Erpify\Organization\Organization\Application\FirstAdministrator;
use Erpify\Organization\Organization\Application\FirstAdministratorInvitation;
use Override;
use RuntimeException;

/**
 * Invites the first administrator for real and fails right after, once it has read what was written.
 *
 * @internal
 */
final class AdministratorInvitedAndThenLost implements FirstAdministrator
{
    public mixed $written = null;

    /**
     * @param Closure(): mixed $invitations how many the unit of work sees
     */
    public function __construct(private readonly FirstAdministrator $inner, private readonly Closure $invitations)
    {
    }

    #[Override]
    public function invite(string $address): FirstAdministratorInvitation
    {
        $this->inner->invite($address);
        $this->written = ($this->invitations)();

        throw new RuntimeException('It failed once the invitation was written.');
    }
}

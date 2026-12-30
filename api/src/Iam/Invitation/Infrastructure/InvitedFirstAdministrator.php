<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Infrastructure;

use Erpify\Iam\Invitation\Application\SendInvitation;
use Erpify\Organization\Organization\Application\FirstAdministrator;
use Erpify\Organization\Organization\Application\FirstAdministratorInvitation;
use Erpify\Shared\Access\Domain\Role;
use Override;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * {@see FirstAdministrator} as an ordinary invitation to administer. Until somebody accepts it the organization has
 * nobody, and whether the address has an account already is not said here either.
 */
#[AsAlias(FirstAdministrator::class)]
final readonly class InvitedFirstAdministrator implements FirstAdministrator
{
    public function __construct(private SendInvitation $invitations)
    {
    }

    #[Override]
    public function invite(#[SensitiveParameter] string $address): FirstAdministratorInvitation
    {
        $written = $this->invitations->write($address, Role::ADMIN);

        return new FirstAdministratorInvitation($written->id, fn (): bool => $this->invitations->mail($written));
    }
}

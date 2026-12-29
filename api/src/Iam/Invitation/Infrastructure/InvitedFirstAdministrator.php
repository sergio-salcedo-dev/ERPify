<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Infrastructure;

use Erpify\Iam\Identity\Application\InviteUser;
use Erpify\Iam\Invitation\Application\SendInvitation;
use Erpify\Iam\Invitation\Domain\Exception\FirstAdministratorHasAccount;
use Erpify\Organization\Organization\Application\FirstAdministrator;
use Erpify\Organization\Organization\Application\FirstAdministratorInvitation;
use Erpify\Shared\Access\Domain\Role;
use Override;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * {@see FirstAdministrator} as an ordinary invitation to administer: the person chooses their own password, and proves
 * that the address is theirs, before the organization has anybody.
 */
#[AsAlias(FirstAdministrator::class)]
final readonly class InvitedFirstAdministrator implements FirstAdministrator
{
    public function __construct(
        private InviteUser $inviteUser,
        private SendInvitation $invitations,
    ) {
    }

    #[Override]
    public function invite(#[SensitiveParameter] string $address): FirstAdministratorInvitation
    {
        if (null !== $this->inviteUser->whoeverHas($address)?->getId()) {
            throw new FirstAdministratorHasAccount();
        }

        $written = $this->invitations->write($address, Role::ADMIN);

        return new FirstAdministratorInvitation($written->id, fn (): bool => $this->invitations->mail($written));
    }
}

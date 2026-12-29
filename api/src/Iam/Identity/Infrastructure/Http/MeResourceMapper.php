<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Http;

use Erpify\Iam\Identity\Application\Resource\ActiveSessionView;
use Erpify\Iam\Identity\Application\Resource\MeResource;
use Erpify\Iam\Identity\Domain\Repository\TotpFactorRepository;
use Erpify\Iam\Identity\Infrastructure\Security\ActiveMembership;
use Erpify\Iam\Identity\Infrastructure\Security\PermissionResolver;
use Erpify\Iam\Identity\Infrastructure\Security\SecurityUser;
use LogicException;

/**
 * Maps the authenticated {@see SecurityUser} to the {@see MeResource} wire contract. The roles are the ones the person
 * holds in the organization their session acts for, and the permissions are derived from them here in one pass, from
 * the same source every permission is decided with ({@see ActiveMembership}).
 *
 * Whether the identity holds an enabled second factor is read from the factor's own table in one unlocked statement,
 * the read the back-office detail makes: a rendering hint true only of the instant it was read, since every act the
 * client takes on it is re-decided under the factor's row lock.
 */
final readonly class MeResourceMapper
{
    public function __construct(
        private PermissionResolver $permissionResolver,
        private TotpFactorRepository $factors,
        private ActiveMembership $membership,
    ) {
    }

    public function toResource(SecurityUser $user, ActiveSessionView $session): MeResource
    {
        $id = $user->id() ?? throw new LogicException('An authenticated identity must have an id.');
        $roles = $this->membership->rolesOf($id);

        return new MeResource(
            id: $id,
            email: $user->getUserIdentifier(),
            roles: $roles,
            permissions: $this->permissionResolver->forRoles($roles),
            hasAvatar: $user->hasAvatar(),
            secondFactorEnabled: $this->factors->hasEnabledFactor($id),
            memberships: $session->memberships,
            chooseOrganization: $session->chooseOrganization,
            sessionTag: $session->sessionTag,
        );
    }
}

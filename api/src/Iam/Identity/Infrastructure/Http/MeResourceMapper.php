<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Http;

use Erpify\Iam\Identity\Application\Resource\MeResource;
use Erpify\Iam\Identity\Domain\Repository\TotpFactorRepository;
use Erpify\Iam\Identity\Infrastructure\Security\PermissionResolver;
use Erpify\Iam\Identity\Infrastructure\Security\SecurityUser;
use LogicException;

/**
 * Maps the authenticated {@see SecurityUser} to the {@see MeResource} wire contract. The `ROLE_` prefix the
 * firewall adds is a one-way Domain → Symfony mapping, so it is stripped here to hand the PWA the domain role
 * names it stores — the reverse of {@see SecurityUser::getRoles()}.
 *
 * The bare names that strip yields are exactly what {@see PermissionResolver} expects, so the permission set
 * is derived from them here in one pass — the resource never sees a `ROLE_`-prefixed token.
 *
 * Whether the identity holds an enabled second factor is read from the factor's own table in one unlocked statement,
 * the read the back-office detail makes: a rendering hint true only of the instant it was read, since every act the
 * client takes on it is re-decided under the factor's row lock.
 */
final readonly class MeResourceMapper
{
    private const string ROLE_PREFIX = 'ROLE_';

    public function __construct(
        private PermissionResolver $permissionResolver,
        private TotpFactorRepository $factors,
    ) {
    }

    public function toResource(SecurityUser $user): MeResource
    {
        $roles = $this->stripRolePrefix($user->getRoles());
        $id = $user->id() ?? throw new LogicException('An authenticated identity must have an id.');

        return new MeResource(
            id: $id,
            email: $user->getUserIdentifier(),
            roles: $roles,
            permissions: $this->permissionResolver->forRoles($roles),
            hasAvatar: $user->hasAvatar(),
            secondFactorEnabled: $this->factors->hasEnabledFactor($id),
        );
    }

    /**
     * @param list<string> $roles
     *
     * @return list<string>
     */
    private function stripRolePrefix(array $roles): array
    {
        return \array_map(
            static fn (string $role): string => \str_starts_with($role, self::ROLE_PREFIX)
                ? \substr($role, \strlen(self::ROLE_PREFIX))
                : $role,
            $roles,
        );
    }
}

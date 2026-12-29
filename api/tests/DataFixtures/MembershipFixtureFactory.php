<?php

declare(strict_types=1);

namespace Erpify\Tests\DataFixtures;

use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Organization\Membership\Domain\Enum\MembershipStatus;
use Erpify\Organization\Organization\Domain\Entity\Organization;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Uuid\Domain\Uuid;
use LogicException;

/**
 * Alice fixture factory for {@see Membership}. `Membership::grant` references the user and organization by
 * id (never by association), so this test-only factory resolves both ids from the referenced fixtures —
 * the domain factory keeps its typed contract and the YAML keeps naming the fixtures it depends on.
 */
final class MembershipFixtureFactory
{
    /**
     * @param list<string> $roleValues what the person may do in the organization
     */
    public static function create(
        User $user,
        Organization $organization,
        array $roleValues = [],
        string $status = 'ACTIVE',
    ): Membership {
        $userId = $user->getId() ?? throw new LogicException('Fixture user must have an id.');
        $organizationId = $organization->getId() ?? throw new LogicException('Fixture organization must have an id.');

        $membership = Membership::grant(
            Uuid::generate(),
            $userId,
            $organizationId,
            ...\array_map(Role::from(...), $roleValues),
        );

        if (MembershipStatus::SUSPENDED === MembershipStatus::from($status)) {
            $membership->suspend();
        }

        return $membership;
    }
}

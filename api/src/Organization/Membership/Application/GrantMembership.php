<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Application;

use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Organization\Membership\Domain\Exception\UserAlreadyMember;
use Erpify\Organization\Membership\Domain\Repository\MembershipRepository;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * Binds a user to the organization the caller names: the published entry point every way of onboarding a person funnels
 * through, so nobody is onboarded without a membership and other contexts depend on this one service alone. A person
 * may hold several, one for each organization. The roles are what the person may do there; with none they sign in and
 * may do nothing.
 */
final readonly class GrantMembership
{
    public function __construct(
        private MembershipRepository $memberships,
    ) {
    }

    /**
     * Call it holding the person's identity row: who may act on their account is decided by where they belong
     * ({@see OrganizationMembers::belongsElsewhere()}), and an act in flight has to see this grant or commit before it.
     *
     * @throws InvalidUuidException when an id is not a well-formed UUID
     * @throws UserAlreadyMember    when the user already belongs to that organization
     */
    public function grantIn(string $organizationId, string $userId, Role ...$roles): Membership
    {
        Uuid::ensure($userId);
        Uuid::ensure($organizationId);

        if (\array_key_exists(\strtolower($organizationId), $this->memberships->standingsOf($userId))) {
            throw new UserAlreadyMember($userId);
        }

        $membership = Membership::grant(Uuid::generate(), $userId, $organizationId, ...$roles);

        $this->memberships->save($membership);

        return $membership;
    }
}

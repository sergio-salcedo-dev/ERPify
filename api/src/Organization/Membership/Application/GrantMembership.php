<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Application;

use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Organization\Membership\Domain\Exception\OrganizationNotProvisioned;
use Erpify\Organization\Membership\Domain\Exception\UserAlreadyMember;
use Erpify\Organization\Membership\Domain\Repository\MembershipRepository;
use Erpify\Organization\Organization\Domain\Repository\OrganizationRepository;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * Binds a user to an organization — the published entry point both user-onboarding paths, the CLI bootstrap and
 * invitation, funnel through, so a user is never onboarded without a membership. A person may hold several, one for
 * each organization. An invitation names the
 * organization that invites; the bootstrap has none to name and gets the installation's only one, so callers in other
 * contexts stay unaware of the organization aggregate and only depend on this one service. The roles are what the
 * person may do there; with none they sign in and may do nothing.
 */
final readonly class GrantMembership
{
    public function __construct(
        private MembershipRepository $memberships,
        private OrganizationRepository $organizations,
    ) {
    }

    /**
     * For the installation's only organization.
     *
     * @throws InvalidUuidException       when the user id is not a well-formed UUID
     * @throws OrganizationNotProvisioned when no organization has been provisioned yet
     * @throws UserAlreadyMember          when the user already belongs to the organization
     */
    public function grant(string $userId, Role ...$roles): Membership
    {
        Uuid::ensure($userId);
        $organization = $this->organizations->findTheOne() ?? throw new OrganizationNotProvisioned();

        return $this->grantIn($organization->getId() ?? throw new OrganizationNotProvisioned(), $userId, ...$roles);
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

        // By the person's own key, because the bootstrap grants with no organization in context.
        if (\array_key_exists(\strtolower($organizationId), $this->memberships->standingsOf($userId))) {
            throw new UserAlreadyMember($userId);
        }

        $membership = Membership::grant(Uuid::generate(), $userId, $organizationId, ...$roles);

        $this->memberships->save($membership);

        return $membership;
    }
}

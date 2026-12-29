<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Session\Application\MoveSessionToOrganization;
use Erpify\Iam\Session\Domain\SessionId;
use Erpify\Organization\Membership\Application\HeldMembership;
use Erpify\Organization\Membership\Application\PersonMemberships;
use Erpify\Organization\Membership\Domain\Exception\MembershipNotFound;

/**
 * Takes the person signed in to another of the organizations they belong to.
 *
 * They name one of their own memberships and never an organization: which organization it is, is read from the row. No
 * credential is asked for, because the same sign-in could have opened either, and none is renewed.
 */
final readonly class SwitchOrganization
{
    public function __construct(
        private PersonMemberships $memberships,
        private MoveSessionToOrganization $moveSession,
    ) {
    }

    /**
     * @param string $activeOrganizationId the organization the current session acts for
     *
     * @throws MembershipNotFound when it is not a membership under which this person may work now
     *
     * @return bool whether the session changed: `false` when that organization is the one they are already in
     */
    public function to(
        string $membershipId,
        SessionId $current,
        string $userId,
        string $activeOrganizationId,
    ): bool {
        $chosen = \array_find(
            $this->memberships->of($userId),
            static fn (HeldMembership $held): bool => $held->isActive() && 0 === \strcasecmp($held->id, $membershipId),
        ) ?? throw new MembershipNotFound();

        if ($chosen->isOf($activeOrganizationId)) {
            $this->moveSession->stay($current);

            return false;
        }

        return $this->moveSession->move($current, $userId, $chosen->organizationId) ?: throw new MembershipNotFound();
    }
}

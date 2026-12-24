<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Application;

use Erpify\Organization\Membership\Application\Query\SearchOrganizationMembersQuery;
use Erpify\Organization\Membership\Domain\Exception\CallerMembershipNotFound;
use Erpify\Organization\Membership\Domain\Exception\MembershipCardinalityViolated;
use Erpify\Organization\Membership\Domain\Projection\OrganizationMemberRow;
use Erpify\Organization\Membership\Domain\Repository\MembershipRepository;
use Erpify\Organization\Membership\Domain\Repository\OrganizationMemberSearchRepository;
use Erpify\Shared\Search\Domain\Page;

/**
 * Read-side handler for {@see SearchOrganizationMembersQuery}: it resolves the caller's organization from the
 * caller's own membership and pages that organization's members through the keyset search port.
 */
final readonly class OrganizationMemberSearcher
{
    public function __construct(
        private MembershipRepository $memberships,
        private OrganizationMemberSearchRepository $members,
    ) {
    }

    /**
     * @throws CallerMembershipNotFound      when the caller has no membership (404)
     * @throws MembershipCardinalityViolated when the caller resolves to more than one membership (500)
     *
     * @return Page<OrganizationMemberRow>
     */
    public function search(SearchOrganizationMembersQuery $query): Page
    {
        $membership = $this->memberships->findByUserId($query->callerId) ?? throw CallerMembershipNotFound::forCaller();

        return $this->members->search($membership->organizationId(), $query->criteria);
    }
}

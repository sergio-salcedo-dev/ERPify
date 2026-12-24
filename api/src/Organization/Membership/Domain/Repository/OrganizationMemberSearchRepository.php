<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Domain\Repository;

use Erpify\Organization\Membership\Domain\Projection\OrganizationMemberRow;
use Erpify\Shared\Search\Domain\Page;
use Erpify\Shared\Search\Domain\SearchCriteria;

/**
 * Read-side keyset search port over one organization's members, distinct from the aggregate-lifecycle
 * {@see MembershipRepository}. The organization is a parameter of the port rather than a filter in the
 * criteria: which organization is listed is never something a client's query can choose.
 */
interface OrganizationMemberSearchRepository
{
    /**
     * @return Page<OrganizationMemberRow>
     */
    public function search(string $organizationId, SearchCriteria $criteria): Page;
}

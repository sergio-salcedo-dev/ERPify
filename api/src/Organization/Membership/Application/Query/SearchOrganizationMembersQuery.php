<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Application\Query;

use Erpify\Shared\Search\Domain\SearchCriteria;

/**
 * Read-side query for the members of the organization `$callerId` belongs to. It carries the caller rather
 * than an organization id: the organization is derived from the caller's membership by the handler
 * ({@see \Erpify\Organization\Membership\Application\OrganizationMemberSearcher}), so no layer above it can
 * name a different one.
 */
final readonly class SearchOrganizationMembersQuery
{
    public function __construct(
        public string $callerId,
        public SearchCriteria $criteria,
    ) {
    }
}

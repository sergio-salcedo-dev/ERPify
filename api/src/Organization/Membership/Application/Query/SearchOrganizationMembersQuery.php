<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Application\Query;

use Erpify\Shared\Search\Domain\SearchCriteria;

/**
 * Read-side query for the members of the organization in context. It names none: the handler
 * ({@see \Erpify\Organization\Membership\Application\OrganizationMemberSearcher}) reads it, so no layer above can ask
 * about a different one.
 */
final readonly class SearchOrganizationMembersQuery
{
    public function __construct(
        public SearchCriteria $criteria,
    ) {
    }
}

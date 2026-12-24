<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Organization\Membership\Application;

use Erpify\Organization\Membership\Domain\Projection\OrganizationMemberRow;
use Erpify\Organization\Membership\Domain\Repository\OrganizationMemberSearchRepository;
use Erpify\Shared\Search\Domain\Page;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Override;

/**
 * {@see OrganizationMemberSearchRepository} double recording which organization each search was scoped to.
 * Recorded rather than inferred from the answer, because "the store was never asked" and "it was asked and
 * held nobody" are the same empty page and a different claim.
 *
 * @internal
 */
final class RecordingOrganizationMemberSearchRepository implements OrganizationMemberSearchRepository
{
    /** @var list<array{string, SearchCriteria}> */
    public array $searches = [];

    /** @var Page<OrganizationMemberRow> */
    public readonly Page $page;

    public function __construct()
    {
        $this->page = Page::empty();
    }

    #[Override]
    public function search(string $organizationId, SearchCriteria $criteria): Page
    {
        $this->searches[] = [$organizationId, $criteria];

        return $this->page;
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Domain\Repository;

use Erpify\Documents\Document\Domain\Projection\DocumentListRow;
use Erpify\Shared\Search\Domain\Page;
use Erpify\Shared\Search\Domain\SearchCriteria;

/**
 * The read side of the document snapshot: metadata only, never the aggregate and never a lock. Reads nothing a
 * transition could be racing for.
 */
interface DocumentListingRepository
{
    /**
     * A keyset page of the organization's documents, newest first by default (`createdAt` descending, the id as the
     * tie-break), with the `state` filter. Erased documents are listed.
     *
     * @return Page<DocumentListRow>
     */
    public function search(string $organizationId, SearchCriteria $criteria): Page;

    public function find(string $organizationId, string $id): ?DocumentListRow;

    /**
     * The rows of the given documents the organization holds, in no particular order; an id it does not hold is simply
     * absent. Ids must be
     * well-formed UUIDs (the caller has validated them). One statement whatever the count.
     *
     * @param list<string> $ids
     *
     * @return list<DocumentListRow>
     */
    public function findMany(string $organizationId, array $ids): array;
}

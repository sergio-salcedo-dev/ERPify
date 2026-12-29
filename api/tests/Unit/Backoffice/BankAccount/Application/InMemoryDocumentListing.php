<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Backoffice\BankAccount\Application;

use Erpify\Documents\Document\Domain\Projection\DocumentListRow;
use Erpify\Documents\Document\Domain\Repository\DocumentListingRepository;
use Erpify\Shared\Search\Domain\Page;
use Erpify\Shared\Search\Domain\SearchCriteria;
use LogicException;
use Override;

/**
 * The Documents listing as the evidence seam reads it: a batch lookup over rows a test planted, counting the calls so
 * a test can assert the seam was not reached at all.
 *
 * @internal
 */
final class InMemoryDocumentListing implements DocumentListingRepository
{
    /** @var list<string> the organization of each batch asked for, in order */
    public array $askedFor = [];

    /**
     * @param array<string, DocumentListRow> $rows           keyed by lower-case id
     * @param string                         $organizationId whose rows they are; any other finds none
     */
    public function __construct(private readonly array $rows, private readonly string $organizationId)
    {
    }

    #[Override]
    public function search(string $organizationId, SearchCriteria $criteria): Page
    {
        throw new LogicException('The evidence seam never searches.');
    }

    #[Override]
    public function find(string $organizationId, string $id): ?DocumentListRow
    {
        throw new LogicException('The evidence seam reads in batches.');
    }

    /**
     * @return DocumentListRow[]
     */
    #[Override]
    public function findMany(string $organizationId, array $ids): array
    {
        $this->askedFor[] = $organizationId;

        if ($organizationId !== $this->organizationId) {
            return [];
        }

        $found = [];

        foreach (\array_unique(\array_map(\strtolower(...), $ids)) as $id) {
            if (isset($this->rows[$id])) {
                $found[] = $this->rows[$id];
            }
        }

        return $found;
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal;

use Doctrine\DBAL\Connection;
use Erpify\Backoffice\Audit\Domain\Repository\AuditTimelineRepository;
use Erpify\Backoffice\Audit\Domain\Repository\AuditTimelineSnapshot;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Override;

/**
 * Walks the timeline's own search page by page over the snapshot's connection, so the filters, the order and the
 * columns are the listing's by construction, and one page is all that is ever in memory.
 */
final readonly class DbalAuditTimelineSnapshot implements AuditTimelineSnapshot
{
    public function __construct(
        private Connection $connection,
        private AuditTimelineRepository $timeline,
        private SearchCriteria $criteria,
    ) {
    }

    #[Override]
    public function entries(): iterable
    {
        $cursor = null;

        do {
            $page = $this->timeline->search(new SearchCriteria(
                cursor: $cursor,
                limit: SearchCriteria::MAX_LIMIT,
                filters: $this->criteria->filters,
                sort: $this->criteria->sort,
                direction: $this->criteria->direction,
            ));

            yield from $page->items;

            $cursor = $page->hasNext ? $page->nextCursor : null;
        } while (null !== $cursor);
    }

    /** Closing the connection ends its transaction: it only read, so there is nothing to commit. */
    #[Override]
    public function close(): void
    {
        $this->connection->close();
    }
}

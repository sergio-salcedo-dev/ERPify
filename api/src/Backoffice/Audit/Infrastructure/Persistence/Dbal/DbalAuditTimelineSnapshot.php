<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal;

use Doctrine\DBAL\Connection;
use Erpify\Backoffice\Audit\Domain\Repository\AuditTimelineRepository;
use Erpify\Backoffice\Audit\Domain\Repository\AuditTimelineSnapshot;
use Erpify\Shared\Http\Infrastructure\Upload\RequestTimeLimit;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Override;

/**
 * Walks the timeline's own search page by page over the snapshot's connection, so the filters, the order and the
 * columns are the listing's by construction, and one page is all that is ever in memory.
 *
 * PHP's time limit is restarted before every page. It is wall-clock time and its expiry is a fatal error, which skips
 * every `catch` and `finally`, so it has to outlast what ends a slow page or a slow client as a failure the
 * application can see: the limits of the snapshot's transaction, and the pace the edge asks of the client.
 */
final readonly class DbalAuditTimelineSnapshot implements AuditTimelineSnapshot
{
    /** Above the life of the snapshot itself ({@see DbalAuditTimelineSnapshots::MAX_SECONDS}). */
    public const int PAGE_BUDGET_SECONDS = 360;

    public function __construct(
        private Connection $connection,
        private AuditTimelineRepository $timeline,
        private string $organizationId,
        private SearchCriteria $criteria,
        private RequestTimeLimit $timeLimit,
    ) {
    }

    #[Override]
    public function entries(): iterable
    {
        $cursor = null;

        do {
            $this->timeLimit->arm(self::PAGE_BUDGET_SECONDS);
            $page = $this->timeline->search($this->organizationId, new SearchCriteria(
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

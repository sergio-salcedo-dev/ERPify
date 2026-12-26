<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Audit\Domain\Repository;

use Erpify\Shared\Search\Domain\SearchCriteria;

/**
 * Read port over the whole matching timeline at one instant, for a caller that must read it more than once and get
 * the same rows each time — unlike {@see AuditTimelineRepository}, whose pages each see the table as it then is.
 */
interface AuditTimelineSnapshots
{
    /**
     * Opens a snapshot of every row matching the criteria's filters, in its order. The cursor and the page size are
     * ignored: a snapshot has no pages. The caller must {@see AuditTimelineSnapshot::close()} it.
     */
    public function open(SearchCriteria $criteria): AuditTimelineSnapshot;
}

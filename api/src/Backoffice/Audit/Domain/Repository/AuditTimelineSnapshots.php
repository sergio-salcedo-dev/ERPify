<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Audit\Domain\Repository;

use Erpify\Backoffice\Audit\Domain\Exception\AuditExportBusy;
use Erpify\Shared\Search\Domain\SearchCriteria;

/**
 * Read port over the whole matching timeline at one instant, for a caller that must read it more than once and get
 * the same rows each time — unlike {@see AuditTimelineRepository}, whose pages each see the table as it then is.
 */
interface AuditTimelineSnapshots
{
    /**
     * Opens a snapshot of every row of the organization matching the criteria's filters, in its order. The cursor and
     * the page size are ignored: a snapshot has no pages. The caller must {@see AuditTimelineSnapshot::close()} it.
     *
     * One identity holds one snapshot at a time, and the deployment a few; the place is given back when it closes.
     *
     * @param string $openedBy the id of the identity it is opened for
     *
     * @throws AuditExportBusy when no place is free
     */
    public function open(string $organizationId, SearchCriteria $criteria, string $openedBy): AuditTimelineSnapshot;
}

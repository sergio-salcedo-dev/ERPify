<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Audit\Domain\Repository;

use Erpify\Backoffice\Audit\Domain\AuditTimelineEntry;

/**
 * The timeline as it stood when the snapshot was first read. It holds a database connection until it is closed.
 */
interface AuditTimelineSnapshot
{
    /**
     * Walks every row from the start, one at a time. Each call yields the same rows, whatever was written, erased or
     * pruned in between.
     *
     * @return iterable<AuditTimelineEntry>
     */
    public function entries(): iterable;

    public function close(): void;
}

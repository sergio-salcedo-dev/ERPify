<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Audit\Domain\Repository;

use Erpify\Backoffice\Audit\Domain\AuditTimelineEntry;
use Erpify\Shared\Search\Domain\Page;
use Erpify\Shared\Search\Domain\SearchCriteria;

/**
 * Read-side port over the append-only `audit_log` table: a keyset-paginated, filterable timeline
 * for investigation. There is deliberately no write counterpart here — Backoffice/Audit consumes
 * the audit trail; the writer lives in `Shared/Audit`.
 *
 * It answers for one organization. Rows that belong to none are in nobody's timeline.
 *
 * Returns the keyset {@see Page} with OPAQUE cursors; link materialization is the responder's job.
 */
interface AuditTimelineRepository
{
    /** @return Page<AuditTimelineEntry> */
    public function search(string $organizationId, SearchCriteria $criteria): Page;
}

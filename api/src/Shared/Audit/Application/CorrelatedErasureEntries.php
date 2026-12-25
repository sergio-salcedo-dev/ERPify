<?php

declare(strict_types=1);

namespace Erpify\Shared\Audit\Application;

/**
 * Counts, on each of the two logs, the rows that must hold no correlation id because of a person's erasure and still
 * hold one. The id joins the row to the logs of its request, which no erasure reaches and some of whose lines name
 * the person, so each such row is re-identifiable. The erasure passes and the writers clear it themselves; this
 * reports the statement that comes to anonymise a row and forgets the id, and the row written by an application
 * version that does not clear it, which can happen while two versions serve side by side.
 *
 * Counts and not ids: the finding is repaired by one statement over the whole log
 * (`docs/deployment-guide.md`, Rollback), and a row id would only copy a reference into whoever reads the report.
 */
interface CorrelatedErasureEntries
{
    /**
     * `audit_log` rows either erasure flag marks as anonymised, or that are erasure evidence.
     */
    public function auditRows(): int;

    /**
     * `event_store` rows that name a pseudonym an erasure minted, or whose event is declared
     * {@see \Erpify\Shared\Event\Domain\StoredUncorrelated}.
     */
    public function eventRows(): int;
}

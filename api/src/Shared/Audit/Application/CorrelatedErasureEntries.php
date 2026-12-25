<?php

declare(strict_types=1);

namespace Erpify\Shared\Audit\Application;

/**
 * Counts the `audit_log` rows an erasure should have left without a correlation id and did not: a row either
 * erasure flag marks as anonymised, or one that is erasure evidence, still carrying one. The id joins the row's
 * pseudonym to the logs of its request, which no erasure reaches, so each such row is re-identifiable. The erasure
 * passes and the writer clear it themselves; this reports the statement that comes to anonymise a row and forgets
 * the column, and the row an earlier build wrote.
 *
 * A count and not the ids: the finding is a defect in a statement, and the row ids name what to repair to whoever
 * reads the table, not to whoever reads a log.
 */
interface CorrelatedErasureEntries
{
    public function count(): int;
}

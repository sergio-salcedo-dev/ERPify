<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Domain\Scanning;

use Erpify\Documents\Document\Domain\OwnedRow;

/**
 * What the scan's sweeps ask of every organization's documents at once. Reads only, and candidates only: the
 * compare-and-set of {@see DocumentScanLeases} runs for the row's organization and re-evaluates every predicate.
 *
 * Each list is one queue for the installation, oldest due first, and never one queue per organization: an organization
 * with a long backlog waits its turn like the others, and one with a single document is not behind all of it.
 */
interface DocumentScanBacklog
{
    /**
     * Promoted `Received` documents due now with both counters under their caps, oldest due first.
     *
     * @return list<OwnedRow>
     */
    public function dueCandidates(int $limit): array;

    /**
     * `Scanning` rows whose lease is expired, with the epoch each held, longest expired first.
     *
     * @return list<ScanLease>
     */
    public function expiredLeases(int $limit): array;

    /**
     * `Received` rows at or above a cap (a constant lowered at a deploy).
     *
     * @return list<OwnedRow>
     */
    public function cappedCandidates(int $limit): array;
}

<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Domain\Scanning;

use Erpify\Documents\Document\Domain\OwnedRow;

/**
 * What the scan's sweeps ask of every organization's documents at once. Reads only, and candidates only: the
 * compare-and-set of {@see DocumentScanLeases} runs for the row's organization and re-evaluates every predicate.
 *
 * No organization can fill a list and leave the others waiting: a scan is slow and few fit in a run, so the due ones
 * take turns, and the other two are paged by a run that leaves out an organization whose rows it cannot settle.
 */
interface DocumentScanBacklog
{
    /**
     * Promoted `Received` documents due now with both counters under their caps, by turns: the oldest due of each
     * organization, then the second oldest of each, and so on; within a turn, the oldest due first.
     *
     * @param list<string> $exceptOrganizations organizations this run takes no more items of
     * @param list<string> $exceptDocuments     documents this run has already tried
     *
     * @return list<OwnedRow>
     */
    public function dueCandidates(int $limit, array $exceptOrganizations = [], array $exceptDocuments = []): array;

    /**
     * `Scanning` rows whose lease is expired, with the epoch each held, in ascending id after `$afterId` when given.
     *
     * @param list<string> $exceptOrganizations organizations this run takes no more items of
     *
     * @return list<ScanLease>
     */
    public function expiredLeases(int $limit, ?string $afterId = null, array $exceptOrganizations = []): array;

    /**
     * `Received` rows at or above a cap (a constant lowered at a deploy), in ascending id after `$afterId` when given.
     *
     * @param list<string> $exceptOrganizations organizations this run takes no more items of
     *
     * @return list<OwnedRow>
     */
    public function cappedCandidates(int $limit, ?string $afterId = null, array $exceptOrganizations = []): array;

    /** How many promoted documents of every organization are `Received`, whether due now or backing off. */
    public function waitingForAScan(): int;
}

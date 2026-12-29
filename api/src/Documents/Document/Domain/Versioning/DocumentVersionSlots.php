<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Domain\Versioning;

use Erpify\Documents\Document\Domain\Exception\SeriesErasureStopped;

/**
 * The successor exclusion of a version series (`docs/adr/documents-custody-log.md` D12). A predecessor's slot is
 * held while any version below it — a child, a grandchild, … — is live: `Received`, `Scanning` or `Ready`.
 * `Quarantined`, `ScanFailed` and `Erased` hold nothing, so a contiguous run of `Erased` versions stops holding the
 * slot the moment its last live descendant is erased or quarantined, and nothing has to be written for that to happen.
 *
 * **Only the transitions that TAKE the slot, or must refuse a closed series, lock the series**: filing a new version
 * and reopening a failed one, a first version included.
 * A version becomes live only under that lock; outside it versions only stop being live, so a concurrent free can cost
 * a take a retryable false conflict and never let two successors through. That is why the erasure, the scan's
 * compare-and-sets, the cap sweep and the replayed erasure take no series lock at all.
 *
 * No method opens a transaction, and a lock is taken in the caller's, except the closing and the reopening of a
 * series: each runs in one of its own.
 */
interface DocumentVersionSlots
{
    /**
     * Takes the series row under `SELECT … FOR UPDATE` until the transaction ends: the mutex of every slot of the
     * series. Taken after the intent and the new scope's keystore row and before any document row.
     *
     * @return bool whether the series still admits a take; `false` once a series erasure has closed it
     */
    public function lockSeries(string $organizationId, string $seriesId): bool;

    /**
     * Closes the series to every later take: one statement in its own transaction, which waits for a take holding the
     * series row, no longer than a lock of the erasure transaction may, and commits before returning. The series
     * erasure calls it before it lists what remains, so a version filed by a take that finished first is listed, and
     * one that starts afterwards is refused. Refused inside a transaction, which would keep the series row locked until
     * it ended.
     *
     * @throws SeriesErasureStopped when a take held the series row past that wait; nothing was changed
     *
     * @return bool whether THIS call closed it; `false` when it was already closed, which the statement itself decides
     *              so that two callers can never both believe they closed it
     */
    public function closeSeries(string $organizationId, string $seriesId): bool;

    /**
     * Opens a closed series again, under the same contract as {@see closeSeries()}. Only the series erasure calls it,
     * and only for the run that closed the series and then failed with its ledger entry certainly not durable, before
     * erasing anything: no other ending leaves a series reopened.
     *
     * @throws SeriesErasureStopped when a take held the series row past the wait; the series stays closed
     */
    public function reopenSeries(string $organizationId, string $seriesId): void;

    /**
     * Whether a live version exists anywhere below the document, read without a lock by one recursive query. Under the
     * series lock it is authoritative for "may a new live child appear here": nothing else can make a version live.
     * `$exceptId` leaves one version out of the answer: the reopen of a failed version asks whether any OTHER version
     * holds the slot, so a reopen that lost the race to a concurrent reopen of the same version reaches its
     * compare-and-set and is refused there as not reopenable, not as a slot conflict.
     */
    public function isSlotHeld(string $organizationId, string $predecessorId, ?string $exceptId = null): bool;

    /**
     * Whether a series erasure has closed the series, read without a lock: the early refusal of a new-version declare.
     * The commit decides again under the series lock ({@see lockSeries()}).
     */
    public function isSeriesClosed(string $organizationId, string $seriesId): bool;
}

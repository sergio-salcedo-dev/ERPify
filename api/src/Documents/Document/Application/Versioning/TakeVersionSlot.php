<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Application\Versioning;

use Erpify\Documents\Document\Domain\DocumentState;
use Erpify\Documents\Document\Domain\Entity\Document;
use Erpify\Documents\Document\Domain\Exception\DocumentNotFound;
use Erpify\Documents\Document\Domain\Exception\PredecessorNotReady;
use Erpify\Documents\Document\Domain\Exception\SeriesClosed;
use Erpify\Documents\Document\Domain\Exception\VersionSlotTaken;
use Erpify\Documents\Document\Domain\Repository\DocumentRepository;
use Erpify\Documents\Document\Domain\Versioning\DocumentVersionSlots;
use Erpify\Shared\Tenancy\Application\TenantContext;

/**
 * The one way a version takes its predecessor's slot (`docs/adr/documents-custody-log.md` D12), shared by the two
 * transitions that make a version live: the new-version commit and the reopen of a failed version. Inside the caller's
 * transaction it takes the series row, then the predecessor row under `FOR UPDATE`, rechecks the predecessor, and only
 * then asks the lock-free recursive read whether a live version already holds the slot.
 *
 * An absent predecessor answers like one that is not `Ready`, so neither caller can learn from that refusal whether an
 * id exists; `VersionSlotTaken` and `SeriesClosed` do say that the predecessor exists and where it stands. Whether the
 * actor may be told is decided before either caller comes here: the reopen is an administrator's, and a new version
 * reaches the commit only through an intent the declare created for a predecessor within that actor's reach
 * ({@see \Erpify\Documents\Document\Domain\Versioning\VersionReach}). A closed series refuses every take with its
 * own answer, which no caller can undo where a predecessor that is not `Ready` yet may still become so; the reopen of
 * a FIRST version has no slot to take, but comes here all the same ({@see forFirstVersionReopen()}) so that a closed
 * series refuses it too.
 * Every method assumes the caller owns the transaction.
 */
final readonly class TakeVersionSlot
{
    public function __construct(
        private DocumentRepository $documents,
        private DocumentVersionSlots $slots,
        private TenantContext $tenant,
    ) {
    }

    /**
     * For a new version: the predecessor must be `Ready`. Answers it as loaded under its lock, so the caller copies the
     * series from the database. The series id is read first without a lock — it never changes — to know which row to
     * lock.
     *
     * @throws PredecessorNotReady when the predecessor is absent or not `Ready`
     * @throws SeriesClosed        when the series erasure has closed the series
     * @throws VersionSlotTaken    when a live version already succeeds it
     */
    public function forNewVersion(string $predecessorId): Document
    {
        $seriesId = $this->documents->findById($this->tenant->organizationId(), $predecessorId)?->seriesId()
            ?? throw PredecessorNotReady::create();
        $predecessor = $this->lockUnderSeries($seriesId, $predecessorId);

        if (DocumentState::Ready !== $predecessor->state()) {
            throw PredecessorNotReady::create();
        }

        $this->ensureFree($predecessorId);

        return $predecessor;
    }

    /**
     * For a reopen of a failed version: the predecessor must not be `Erased` — while the failed version exists its
     * predecessor was `Ready` once, and `Erased` is the only state it can have left for. The version being reopened
     * is left out of the slot read, so two reopens of the same version leave the loser to the compare-and-set that
     * refuses it as not reopenable, and a sibling holding the slot is still the conflict.
     *
     * @throws PredecessorNotReady when the predecessor is `Erased` or absent
     * @throws SeriesClosed        when the series erasure has closed the series
     * @throws VersionSlotTaken    when another live version already holds the slot
     */
    public function forReopen(string $seriesId, string $predecessorId, string $reopeningId): void
    {
        if (DocumentState::Erased === $this->lockUnderSeries($seriesId, $predecessorId)->state()) {
            throw PredecessorNotReady::create();
        }

        $this->ensureFree($predecessorId, $reopeningId);
    }

    /**
     * For the reopen of a failed FIRST version, which has no predecessor and so no slot: it still may not become live
     * in a series its erasure has closed. Takes the series row, which the caller holds until its transaction ends.
     *
     * @throws SeriesClosed when the series erasure has closed the series
     */
    public function forFirstVersionReopen(string $seriesId): void
    {
        $this->lockOpenSeries($seriesId);
    }

    /**
     * @throws SeriesClosed when the series erasure has closed the series
     */
    private function lockOpenSeries(string $seriesId): void
    {
        if (!$this->slots->lockSeries($this->tenant->organizationId(), $seriesId)) {
            throw SeriesClosed::create();
        }
    }

    /**
     * @throws SeriesClosed        when the series erasure has closed the series
     * @throws PredecessorNotReady when the predecessor row is absent
     */
    private function lockUnderSeries(string $seriesId, string $predecessorId): Document
    {
        $this->lockOpenSeries($seriesId);

        try {
            return $this->documents->lockForUpdate($this->tenant->organizationId(), $predecessorId);
        } catch (DocumentNotFound) {
            throw PredecessorNotReady::create();
        }
    }

    /**
     * @throws VersionSlotTaken when a live version is anywhere below the predecessor
     */
    private function ensureFree(string $predecessorId, ?string $exceptId = null): void
    {
        if ($this->slots->isSlotHeld($this->tenant->organizationId(), $predecessorId, $exceptId)) {
            throw VersionSlotTaken::create();
        }
    }
}

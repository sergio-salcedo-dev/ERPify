<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Application\Erasure;

use Erpify\Documents\Document\Domain\DocumentState;
use Erpify\Documents\Document\Domain\Erasure\ErasureLimits;
use Erpify\Documents\Document\Domain\Erasure\ErasureReason;
use Erpify\Documents\Document\Domain\Exception\DocumentNotFound;
use Erpify\Documents\Document\Domain\Exception\ErasureLedgerUnavailable;
use Erpify\Documents\Document\Domain\Exception\ErasureOutcomeUnknown;
use Erpify\Documents\Document\Domain\Exception\SeriesErasureStopped;
use Erpify\Documents\Document\Domain\Repository\DocumentRepository;
use Erpify\Documents\Document\Domain\Repository\DocumentSeriesRepository;
use Erpify\Documents\Document\Domain\Versioning\DocumentVersionSlots;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Persistence\Domain\Exception\TransientTransactionFailure;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Throwable;

/**
 * The operator's erasure of one document, from any state but `Erased`: the document's key is destroyed, its sealed
 * filename and (through the sweep) its sealed object are gone, and its digest, size and custody stay.
 *
 * **Order is the contract.** The voter and the id check ran before this; then the row is read (404), an `Erased` row
 * answers as the first call did and writes nothing, and only then is the entry written to the ledger — off this host,
 * synchronously, with a bounded timeout and no database lock or transaction held, because a ledger that is slow must
 * never pin a row. The entry is durable before the key is destroyed, which is the whole point: a restore to an older
 * dump can then replay it. A failure before the entry is durable leaves the document untouched and the request
 * retryable; a timeout is outcome-unknown and says so, since an entry that landed is finished by the completion sweep.
 * Only then does {@see ApplyErasure} run its one transaction.
 *
 * **A series is erased version by version** ({@see eraseSeries()}): each one is this same erasure, newest first, so
 * the ledger entry precedes every key it destroys and no transaction holds more than one document. An erasure never
 * takes the series lock, because it only ever frees a version slot; the series is closed to new takes once, up front,
 * and opened again only when its first ledger entry was certainly not durable ({@see eraseSeries()}).
 *
 * This class has no replay mode and takes no parameter that skips the ledger: the restore and the sweep go through
 * {@see ReplayErasure}, which a gate holds to exactly two callers.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the ledger, its three endings, the transaction and their problems
 */
final readonly class EraseDocument
{
    /**
     * SQLSTATEs a failed erasure transaction is classified by: `55P03` lock_not_available, `57014` query_canceled.
     * Pairs rather than a map, because PHP turns the all-digit key `'57014'` into an integer.
     */
    private const array SQLSTATE_CAUSES = [['55P03', 'lock-timeout'], ['57014', 'statement-timeout']];

    public function __construct(
        private DocumentRepository $documents,
        private ErasureLedger $ledger,
        private ApplyErasure $applyErasure,
        private LoggerInterface $logger,
        private DocumentSeriesRepository $series,
        private DocumentVersionSlots $slots,
        private Clock $clock,
        private TenantContext $tenant,
    ) {
    }

    /**
     * @throws DocumentNotFound         when no document has this id
     * @throws ErasureLedgerUnavailable when the ledger entry is certainly not durable; nothing was erased
     * @throws ErasureOutcomeUnknown    when the ledger write timed out, or the transaction failed once it was durable;
     *                                  nothing was erased by this call and the sweep may finish it
     *
     * @return bool whether THIS call moved the document to `Erased`; a repeat, or a race another erasure won, is false
     */
    public function erase(string $documentId, ErasureReason $reason, string $operatorId): bool
    {
        Uuid::ensure($documentId);
        Uuid::ensure($operatorId);

        $documentId = \strtolower($documentId);
        $document = $this->documents->findById(
            $this->tenant->organizationId(),
            $documentId,
        ) ?? throw DocumentNotFound::create();

        if (DocumentState::Erased === $document->state()) {
            return false;
        }

        try {
            $this->ledger->record($document->scopeId());
        } catch (LedgerWriteTimedOut) {
            $this->logger->error('The erasure ledger write timed out; the outcome is unknown.', [
                'documentId' => $documentId,
            ]);

            throw ErasureOutcomeUnknown::create();
        } catch (LedgerWriteFailed) {
            $this->logger->error('The erasure ledger could not be written; nothing was erased.', [
                'documentId' => $documentId,
            ]);

            throw ErasureLedgerUnavailable::create();
        }

        try {
            $erased = $this->applyErasure->apply($documentId, $operatorId, $reason->value);
        } catch (Throwable $throwable) {
            // The entry is durable, so the erasure WILL be finished: by the completion sweep, with the system's reason.
            // Whatever stopped this transaction — a lock or statement timeout, a keystore or database fault — the
            // honest answer is the one for a write that timed out: this call erased nothing and it may still complete.
            $this->logger->error('The erasure transaction failed after the ledger entry was made durable.', [
                'documentId' => $documentId,
                'cause' => $this->causeOf($throwable),
            ]);

            throw ErasureOutcomeUnknown::create();
        }

        if ($erased) {
            $this->logger->info('A document was erased by an operator.', [
                'documentId' => $documentId,
                'reason' => $reason->value,
            ]);
        }

        return $erased;
    }

    /**
     * Erases every version of a series that is not `Erased`, newest first, each through {@see erase()} — its own ledger
     * entry and its own transaction, so a version erased is never undone by a later failure — and reports what remains.
     *
     * The series is closed first (`DocumentVersionSlots::closeSeries()`, outside every erasure transaction), so no
     * version can be filed or reopened in it from then on and the run terminates. The closing is definitive except in
     * one case: when this call closed the series and its first ledger entry was certainly not durable
     * ({@see ErasureLedgerUnavailable}), nothing has been erased or recorded, so the series is opened again before the
     * run answers. It is never opened again after {@see ErasureOutcomeUnknown} (an entry may have landed and
     * the completion sweep may finish the erasure), after this call erased a version, or when the series was already
     * closed on entry (an earlier run may have left either behind). The run is repeatable: a failure stops it where it
     * stands, the versions erased before it stay erased and a repeat continues from there.
     *
     * It starts no version once {@see ErasureLimits::SERIES_START_BUDGET_SECONDS} have passed and then returns with a
     * non-empty `remaining`, the series closed: a run that ends by itself reports where it stands, and one cut from
     * outside reports nothing. The first version is always started, whatever the closing waited, so no call ends having
     * tried nothing; it advances when that version's ledger write lands within its own bound.
     *
     * A failure of a version or of the closing answers {@see SeriesErasureStopped}, never the single erasure's problem:
     * a version may already be gone, and the ones after the failure were never started. A first closing refused because
     * a take held the series past the lock wait erases nothing.
     *
     * @throws DocumentNotFound     when no document belongs to the series
     * @throws SeriesErasureStopped when a version's ledger write or transaction failed, or the series row stayed held
     */
    public function eraseSeries(string $seriesId, ErasureReason $reason, string $operatorId): SeriesErasure
    {
        Uuid::ensure($seriesId);
        Uuid::ensure($operatorId);

        $seriesId = \strtolower($seriesId);
        $organizationId = $this->tenant->organizationId();

        if (!$this->series->exists($organizationId, $seriesId)) {
            throw DocumentNotFound::create();
        }

        // Read before the closing, which waits for a take in flight: that wait is part of what the caller waits.
        $startNoMoreAt = $this->clock->now()->modify(
            \sprintf('+%d seconds', ErasureLimits::SERIES_START_BUDGET_SECONDS),
        );

        // Closed first and committed on its own, so what is listed next already includes any version a take filed
        // before it, and a take that starts afterwards is refused: the run ends instead of chasing new versions.
        $closedByThisCall = $this->slots->closeSeries($organizationId, $seriesId);

        $erased = [];

        try {
            foreach ($this->series->unerasedNewestFirst($organizationId, $seriesId) as $position => $documentId) {
                if ($position > 0 && $this->clock->now() >= $startNoMoreAt) {
                    break;
                }

                if ($this->erase($documentId, $reason, $operatorId)) {
                    $erased[] = $documentId;
                }
            }
        } catch (ErasureLedgerUnavailable|ErasureOutcomeUnknown $failure) {
            if ($closedByThisCall && [] === $erased) {
                $this->reopenWhenNothingLanded($seriesId, $failure);
            }

            throw SeriesErasureStopped::because($failure);
        }

        // Idempotent: it stamps nothing when the series is closed, and closes it again when a concurrent run that had
        // closed it and failed opened it in the meantime.
        $this->slots->closeSeries($organizationId, $seriesId);

        $erasure = new SeriesErasure(
            $seriesId,
            $erased,
            $this->series->unerasedNewestFirst($organizationId, $seriesId),
        );
        $this->logRun($erasure, $reason);

        return $erasure;
    }

    /**
     * Only an entry that is certainly not durable leaves nothing to finish: one whose outcome is unknown may have
     * landed.
     */
    private function reopenWhenNothingLanded(
        string $seriesId,
        ErasureLedgerUnavailable|ErasureOutcomeUnknown $failure,
    ): void {
        if ($failure instanceof ErasureLedgerUnavailable) {
            $this->slots->reopenSeries($this->tenant->organizationId(), $seriesId);
        }
    }

    private function logRun(SeriesErasure $erasure, ErasureReason $reason): void
    {
        [$level, $message] = [] === $erasure->remaining
            ? [LogLevel::INFO, 'A document series was erased by an operator.']
            : [LogLevel::WARNING, 'A document series erasure ended with versions left to erase.'];

        $this->logger->log($level, $message, [
            'seriesId' => $erasure->seriesId,
            'reason' => $reason->value,
            'erased' => \count($erasure->erased),
            'remaining' => \count($erasure->remaining),
        ]);
    }

    /**
     * A slug for why the transaction failed, read from the chain's SQLSTATEs and class names and never from a message,
     * which can quote a statement or a key.
     */
    private function causeOf(Throwable $failure): string
    {
        for ($cause = $failure; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
            $slug = $this->slugOf($cause);

            if (null !== $slug) {
                return $slug;
            }
        }

        return 'erasure-transaction-failed';
    }

    /**
     * The slug one link of the chain answers for, or null when it says nothing: a SQLSTATE in its text wins over its
     * class, in the order of {@see self::SQLSTATE_CAUSES}.
     */
    private function slugOf(Throwable $cause): ?string
    {
        foreach (self::SQLSTATE_CAUSES as [$sqlState, $slug]) {
            if (\str_contains($cause->getMessage(), $sqlState)) {
                return $slug;
            }
        }

        return $cause instanceof TransientTransactionFailure ? 'transient-transaction-failure' : null;
    }
}

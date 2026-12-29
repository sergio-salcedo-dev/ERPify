<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Application\Scanning;

use Erpify\Documents\Document\Application\Upload\SweepBudget;
use Erpify\Documents\Document\Domain\OwnedRow;
use Erpify\Documents\Document\Domain\Scanning\DocumentScanBacklog;
use Erpify\Documents\Document\Domain\Scanning\MalwareScanner;
use Erpify\Shared\Tenancy\Application\OrganizationScope;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The scan sweep: the only driver of a scan. The row is the obligation (`state`, `promoted_at`, `next_scan_at` and
 * the two counters), and the {@see \Erpify\Documents\Document\Infrastructure\Messenger\ScanDocumentMessage} only wakes
 * a pass early, so a lost or duplicate message changes nothing.
 *
 * A scanner that fails its probe leaves every `Received` row untouched: no claim, no epoch, no attempt, no custody
 * row, so an outage never moves a document toward `ScanFailed`. {@see WatchScanner} is told either way, and is what
 * says so. Once a return finds the scanner down the run claims
 * nothing more.
 *
 * A pass is bounded in documents and in the time it may START another, because the scheduler worker that runs it
 * also owns the upload reaper's one-minute cadence, whose margin is computed on it.
 *
 * A document whose scan raises an unexpected fault is logged by id and passed over, so one poisoned row never stops
 * the batch; its lease lapses and the expiry sweep takes it back.
 *
 * Organizations take turns, so a backlog of thousands delays another organization's document by its own turn and not by
 * the backlog.
 */
final readonly class ScanDueDocuments
{
    public const int BATCH = 10;

    /** No new document is started after this many seconds of one pass. */
    public const int START_BUDGET_SECONDS = 60;

    public function __construct(
        private DocumentScanBacklog $backlog,
        private MalwareScanner $scanner,
        private ScanDocument $scanDocument,
        private OrganizationScope $organizations,
        private WatchScanner $watch,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return int how many documents this pass left in a terminal state (`Ready`, `Quarantined` or `ScanFailed`)
     */
    public function run(int $limit = self::BATCH): int
    {
        if (!$this->scanner->probe()) {
            $this->watch->silent();

            return 0;
        }

        $this->watch->answered();

        $health = new ScannerHealth($this->scanner);
        $budget = new SweepBudget($limit);
        $started = \hrtime(true);
        $mayStart = static fn (): bool => !$budget->exhausted()
            && !$health->knownDown()
            && (\hrtime(true) - $started) / 1_000_000_000 < self::START_BUDGET_SECONDS;
        $tried = [];

        do {
            $page = $this->backlog->dueCandidates($limit, $budget->leftOut(), $tried);

            foreach ($page as $due) {
                if (!$mayStart()) {
                    break;
                }

                if (!$budget->leavesOut($due->organizationId)) {
                    $this->scanWithin($budget, $due, $health);
                    $tried[] = $due->id;
                }
            }
        } while (\count($page) >= $limit && $mayStart());

        $this->reportSetAside($budget);

        return $budget->finishedCount();
    }

    private function reportSetAside(SweepBudget $budget): void
    {
        if ([] !== $budget->setAside()) {
            $this->logger->error('The scan sweep set organizations aside after consecutive failures.', [
                'organizationIds' => $budget->setAside(),
                'failures' => SweepBudget::MAX_CONSECUTIVE_FAILURES,
                'decided' => $budget->finishedCount(),
            ]);
        }
    }

    private function scanWithin(SweepBudget $budget, OwnedRow $due, ScannerHealth $health): void
    {
        try {
            $result = $this->organizations->within(
                $due->organizationId,
                fn (): ScanResult => $this->scanDocument->scan($due->id, $health),
            );
        } catch (Throwable $throwable) {
            $this->logger->error('A document could not be scanned; the batch goes on.', [
                'documentId' => $due->id,
                'exceptionClass' => $throwable::class,
            ]);
            $budget->failed($due->organizationId);

            return;
        }

        \in_array($result, [ScanResult::Ready, ScanResult::Quarantined, ScanResult::Failed], true)
            ? $budget->finished($due->organizationId)
            : $budget->passed($due->organizationId);
    }
}

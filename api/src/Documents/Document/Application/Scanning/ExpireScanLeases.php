<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Application\Scanning;

use Erpify\Documents\Document\Application\AppendCustody;
use Erpify\Documents\Document\Application\Upload\SweepBudget;
use Erpify\Documents\Document\Domain\CustodyEvent;
use Erpify\Documents\Document\Domain\Scanning\DocumentScanBacklog;
use Erpify\Documents\Document\Domain\Scanning\DocumentScanLeases;
use Erpify\Documents\Document\Domain\Scanning\MalwareScanner;
use Erpify\Documents\Document\Domain\Scanning\ReturnOutcome;
use Erpify\Documents\Document\Domain\Scanning\ScanLease;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Tenancy\Application\OrganizationScope;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Takes back a scan whose worker died or stalled: a `Scanning` row whose lease the database finds lapsed returns to
 * `Received` under the same accounting as any other return with no verdict. Each return is a compare-and-set on
 * the stale epoch and on `lease_expires_at < NOW()`, evaluated inside the UPDATE, so a worker that heartbeats at the
 * last moment wins and this sweep changes nothing.
 *
 * The scanner is probed once per run, and only when there is a lapsed lease to account.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the ports of one sweep, and what it answers each with
 */
final readonly class ExpireScanLeases
{
    public const int BATCH = 100;

    public function __construct(
        private DocumentScanLeases $leases,
        private DocumentScanBacklog $backlog,
        private MalwareScanner $scanner,
        private AppendCustody $custody,
        private TransactionManager $transactionManager,
        private OrganizationScope $organizations,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return int how many leases this run took back
     */
    public function run(int $limit = self::BATCH): int
    {
        $health = new ScannerHealth($this->scanner);
        $budget = new SweepBudget($limit);
        $after = null;

        while (!$budget->exhausted()) {
            $page = $this->backlog->expiredLeases($limit, $after, $budget->leftOut());

            foreach ($page as $lease) {
                $after = $lease->documentId;

                if ($budget->leavesOut($lease->organizationId)) {
                    continue;
                }

                $this->expireWithin($budget, $lease, $health);

                if ($budget->exhausted()) {
                    break;
                }
            }

            if (\count($page) < $limit) {
                break;
            }
        }

        if ([] !== $budget->setAside()) {
            $this->logger->error('The scan lease expiry set organizations aside after consecutive failures.', [
                'organizationIds' => $budget->setAside(),
                'failures' => SweepBudget::MAX_CONSECUTIVE_FAILURES,
                'returned' => $budget->finishedCount(),
            ]);
        }

        return $budget->finishedCount();
    }

    private function expireWithin(SweepBudget $budget, ScanLease $lease, ScannerHealth $health): void
    {
        try {
            // Asked before the transaction opens: a probe is a network wait, and no lock is held across it.
            $down = $health->isDown();
            $outcome = $this->organizations->within(
                $lease->organizationId,
                fn (): ReturnOutcome => $this->takeBack($lease, $down),
            );
        } catch (Throwable $throwable) {
            $this->logger->error('A lapsed scan lease could not be taken back; the batch goes on.', [
                'documentId' => $lease->documentId,
                'exceptionClass' => $throwable::class,
            ]);
            $budget->failed($lease->organizationId);

            return;
        }

        if (ReturnOutcome::Failed === $outcome) {
            $this->logger->error('A document reached its scan return cap and will not be retried.', [
                'documentId' => $lease->documentId,
                'reason' => 'return-cap-reached',
            ]);
        }

        ReturnOutcome::Lost === $outcome
            ? $budget->passed($lease->organizationId)
            : $budget->finished($lease->organizationId);
    }

    private function takeBack(ScanLease $lease, bool $scannerDown): ReturnOutcome
    {
        return $this->transactionManager->transactional(
            function () use ($lease, $scannerDown): ReturnOutcome {
                $outcome = $this->leases->returnToReceived(
                    $lease->organizationId,
                    $lease->documentId,
                    $lease->epoch,
                    $scannerDown,
                    true,
                );

                if (ReturnOutcome::Failed === $outcome) {
                    $this->custody->append($lease->documentId, CustodyEvent::ScanFailed, null);
                }

                return $outcome;
            },
        );
    }
}

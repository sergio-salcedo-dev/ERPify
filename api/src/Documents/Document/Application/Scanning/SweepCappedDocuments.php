<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Application\Scanning;

use Erpify\Documents\Document\Application\AppendCustody;
use Erpify\Documents\Document\Application\Upload\SweepBudget;
use Erpify\Documents\Document\Domain\CustodyEvent;
use Erpify\Documents\Document\Domain\OwnedRow;
use Erpify\Documents\Document\Domain\Scanning\DocumentScanBacklog;
use Erpify\Documents\Document\Domain\Scanning\DocumentScanLeases;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Tenancy\Application\OrganizationScope;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Ends in `ScanFailed` a `Received` row found at or above a cap: a constant lowered at a deploy leaves rows the
 * claim predicate no longer admits and no return would ever reach. The compare-and-set re-evaluates the cap, so a
 * row an operator reopened meanwhile is left alone.
 */
final readonly class SweepCappedDocuments
{
    public const int BATCH = 100;

    public function __construct(
        private DocumentScanLeases $leases,
        private DocumentScanBacklog $backlog,
        private AppendCustody $custody,
        private TransactionManager $transactionManager,
        private OrganizationScope $organizations,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return int how many documents this run ended
     */
    public function run(int $limit = self::BATCH): int
    {
        $budget = new SweepBudget($limit);
        $after = null;

        while (!$budget->exhausted()) {
            $page = $this->backlog->cappedCandidates($limit, $after, $budget->leftOut());

            foreach ($page as $capped) {
                $after = $capped->id;

                if ($budget->leavesOut($capped->organizationId)) {
                    continue;
                }

                $this->failWithin($budget, $capped);

                if ($budget->exhausted()) {
                    break;
                }
            }

            if (\count($page) < $limit) {
                break;
            }
        }

        if ([] !== $budget->setAside()) {
            $this->logger->error('The cap sweep set organizations aside after consecutive failures.', [
                'organizationIds' => $budget->setAside(),
                'failures' => SweepBudget::MAX_CONSECUTIVE_FAILURES,
                'ended' => $budget->finishedCount(),
            ]);
        }

        return $budget->finishedCount();
    }

    private function failWithin(SweepBudget $budget, OwnedRow $capped): void
    {
        try {
            $ended = $this->organizations->within($capped->organizationId, fn (): bool => $this->failOne($capped));
            $ended ? $budget->finished($capped->organizationId) : $budget->passed($capped->organizationId);
        } catch (Throwable $throwable) {
            $this->logger->error('A capped document could not be ended; the batch goes on.', [
                'documentId' => $capped->id,
                'exceptionClass' => $throwable::class,
            ]);
            $budget->failed($capped->organizationId);
        }
    }

    private function failOne(OwnedRow $capped): bool
    {
        return $this->transactionManager->transactional(function () use ($capped): bool {
            if (!$this->leases->failCapped($capped->organizationId, $capped->id)) {
                return false;
            }

            $this->custody->append($capped->id, CustodyEvent::ScanFailed, null);

            return true;
        });
    }
}

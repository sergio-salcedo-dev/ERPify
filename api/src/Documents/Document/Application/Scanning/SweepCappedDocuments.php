<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Application\Scanning;

use Erpify\Documents\Document\Application\AppendCustody;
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
        $failed = 0;

        foreach ($this->backlog->cappedCandidates($limit) as $capped) {
            try {
                $ended = $this->organizations->within(
                    $capped->organizationId,
                    fn (): bool => $this->failOne($capped),
                );
                $failed += $ended ? 1 : 0;
            } catch (Throwable $throwable) {
                $this->logger->error('A capped document could not be ended; the batch goes on.', [
                    'documentId' => $capped->id,
                    'exceptionClass' => $throwable::class,
                ]);
            }
        }

        return $failed;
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

<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Application\Upload;

use DateTimeImmutable;
use Erpify\Documents\Document\Domain\Repository\UploadIntentRepository;
use Erpify\Documents\Document\Domain\Upload\UploadBacklog;
use Erpify\Documents\Document\Domain\UploadLimits;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Tenancy\Application\OrganizationScope;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Deletes `Committed` intents older than {@see UploadLimits::COMMITTED_RETENTION_SECONDS}. Until then the
 * intent keeps holding its key, so a replay is answered from it; afterwards the document's own `UNIQUE` on the
 * key hash and the declare step's re-read take over, which is why nothing is lost by the deletion.
 */
final readonly class PruneCommittedIntents
{
    public function __construct(
        private UploadIntentRepository $intents,
        private UploadBacklog $backlog,
        private TransactionManager $transactionManager,
        private OrganizationScope $organizations,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return int how many intents this run deleted
     */
    public function prune(int $limit): int
    {
        $cutoff = $this->intents->now()->modify(\sprintf('-%d seconds', UploadLimits::COMMITTED_RETENTION_SECONDS));
        $deleted = 0;
        $setAside = [];

        do {
            $failures = \count($setAside);
            $deleted += $this->prunePage($cutoff, $limit - $deleted, $setAside);
            // Another page only when a failure left room in this one; what a page deletes is the run's work.
        } while (
            \count($setAside) > $failures
            && \count($setAside) < SweepBudget::MAX_ORGANIZATIONS_SET_ASIDE
            && $deleted < $limit
        );

        if ([] !== $setAside) {
            $this->logger->error('Committed upload intents of some organizations could not be pruned.', [
                'organizationIds' => $setAside,
                'deleted' => $deleted,
            ]);
        }

        return $deleted;
    }

    /**
     * @param list<string> $setAside the organizations whose deletion failed, which this adds to
     */
    private function prunePage(DateTimeImmutable $cutoff, int $limit, array &$setAside): int
    {
        $idsByOrganization = [];

        foreach ($this->backlog->committedBefore($cutoff, $limit, $setAside) as $candidate) {
            $idsByOrganization[$candidate->organizationId][] = $candidate->id;
        }

        $deleted = 0;

        foreach ($idsByOrganization as $organizationId => $ids) {
            try {
                $deleted += $this->organizations->within(
                    $organizationId,
                    fn (): int => $this->transactionManager->transactional(
                        fn (): int => $this->intents->deleteCommittedAmong($organizationId, $ids, $cutoff),
                    ),
                );
            } catch (Throwable $throwable) {
                $this->logger->error('Committed upload intents could not be pruned; the run goes on.', [
                    'organizationId' => $organizationId,
                    'exceptionClass' => $throwable::class,
                ]);
                $setAside[] = $organizationId;
            }
        }

        return $deleted;
    }
}

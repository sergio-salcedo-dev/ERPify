<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Application\Upload;

use Erpify\Documents\Document\Domain\Repository\UploadIntentRepository;
use Erpify\Documents\Document\Domain\Upload\UploadBacklog;
use Erpify\Documents\Document\Domain\UploadLimits;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Tenancy\Application\OrganizationScope;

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
    ) {
    }

    /**
     * @return int how many intents this run deleted
     */
    public function prune(int $limit): int
    {
        $cutoff = $this->intents->now()->modify(\sprintf('-%d seconds', UploadLimits::COMMITTED_RETENTION_SECONDS));
        $idsByOrganization = [];

        foreach ($this->backlog->committedBefore($cutoff, $limit) as $candidate) {
            $idsByOrganization[$candidate->organizationId][] = $candidate->id;
        }

        $deleted = 0;

        foreach ($idsByOrganization as $organizationId => $ids) {
            $deleted += $this->organizations->within(
                $organizationId,
                fn (): int => $this->transactionManager->transactional(
                    fn (): int => $this->intents->deleteCommittedAmong($organizationId, $ids, $cutoff),
                ),
            );
        }

        return $deleted;
    }
}

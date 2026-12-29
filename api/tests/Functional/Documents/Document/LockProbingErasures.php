<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Documents\Document;

use Closure;
use Erpify\Documents\Document\Domain\Erasure\DocumentErasures;
use Override;

/**
 * The real erasure statements that report, through `$probe`, each time the transaction starts and just before the
 * compare-and-set runs.
 *
 * @internal
 */
final readonly class LockProbingErasures implements DocumentErasures
{
    /**
     * @param Closure(string): void $probe called with `bound` and `before-cas`
     */
    public function __construct(private DocumentErasures $inner, private Closure $probe)
    {
    }

    #[Override]
    public function boundTransactionTime(): void
    {
        $this->inner->boundTransactionTime();
        ($this->probe)('bound');
    }

    #[Override]
    public function markErased(string $organizationId, string $documentId): bool
    {
        ($this->probe)('before-cas');

        return $this->inner->markErased($organizationId, $documentId);
    }

    #[Override]
    public function markObjectDeleted(string $organizationId, string $documentId): bool
    {
        return $this->inner->markObjectDeleted($organizationId, $documentId);
    }

    #[Override]
    public function reopenObjectDeletion(string $organizationId, string $documentId): bool
    {
        return $this->inner->reopenObjectDeletion($organizationId, $documentId);
    }
}

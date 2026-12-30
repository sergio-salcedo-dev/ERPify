<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Documents\Document;

use Closure;
use Erpify\Documents\Document\Domain\Entity\Document;
use Erpify\Documents\Document\Domain\Entity\DocumentCustody;
use Erpify\Documents\Document\Domain\Repository\DocumentRepository;
use Override;

/**
 * Wraps the production document repository so a test can ask, at the instant the uploader rewrite is about to
 * run, what the transaction already holds.
 *
 * @internal
 */
final readonly class ProbingDocumentRepository implements DocumentRepository
{
    /**
     * @param Closure(): void $beforeAnonymise
     */
    public function __construct(
        private DocumentRepository $inner,
        private Closure $beforeAnonymise,
    ) {
    }

    #[Override]
    public function add(Document $document, DocumentCustody $firstCustody): void
    {
        $this->inner->add($document, $firstCustody);
    }

    #[Override]
    public function lockForUpdate(string $organizationId, string $id): Document
    {
        return $this->inner->lockForUpdate($organizationId, $id);
    }

    #[Override]
    public function anonymiseUploader(string $subjectId, ?string $organizationId = null): int
    {
        ($this->beforeAnonymise)();

        return $this->inner->anonymiseUploader($subjectId, $organizationId);
    }

    #[Override]
    public function findById(string $organizationId, string $id): ?Document
    {
        return $this->inner->findById($organizationId, $id);
    }

    #[Override]
    public function findByIdempotencyKeyHash(string $organizationId, string $keyHash): ?Document
    {
        return $this->inner->findByIdempotencyKeyHash($organizationId, $keyHash);
    }

    #[Override]
    public function existsForScope(string $organizationId, string $scopeId): bool
    {
        return $this->inner->existsForScope($organizationId, $scopeId);
    }

    #[Override]
    public function markPromoted(string $organizationId, string $id): bool
    {
        return $this->inner->markPromoted($organizationId, $id);
    }
}

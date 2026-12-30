<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Documents\Document;

use Erpify\Documents\Document\Domain\Entity\Document;
use Erpify\Documents\Document\Domain\Entity\DocumentCustody;
use Erpify\Documents\Document\Domain\Repository\DocumentRepository;
use Override;
use RuntimeException;

/**
 * Wraps the production document repository so that `findById()` answers once and then fails: the snapshot a read
 * begins with succeeds, and the re-read that decides whether an erasure explains a failure does not.
 *
 * @internal
 */
final class DocumentRepositoryThatFailsToReRead implements DocumentRepository
{
    private int $lookups = 0;

    public function __construct(private readonly DocumentRepository $inner)
    {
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
        return $this->inner->anonymiseUploader($subjectId, $organizationId);
    }

    #[Override]
    public function findById(string $organizationId, string $id): ?Document
    {
        if (++$this->lookups > 1) {
            throw new RuntimeException('the database went away');
        }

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

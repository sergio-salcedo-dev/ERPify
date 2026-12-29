<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Documents\Document;

use DateTimeImmutable;
use Erpify\Documents\Document\Domain\Entity\UploadIntent;
use Erpify\Documents\Document\Domain\Repository\UploadIntentRepository;
use Override;
use RuntimeException;

/**
 * The real intent repository, except that locking a row fails as a lost connection or a deadlock would: what a
 * heartbeat meets when the database, not the lease, is what went wrong.
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") the repository port, delegated
 */
final readonly class FaultingLockIntentRepository implements UploadIntentRepository
{
    public function __construct(private UploadIntentRepository $inner, private RuntimeException $fault)
    {
    }

    #[Override]
    public function lockForUpdate(string $organizationId, string $id): ?UploadIntent
    {
        throw $this->fault;
    }

    #[Override]
    public function now(): DateTimeImmutable
    {
        return $this->inner->now();
    }

    #[Override]
    public function insertUnlessKeyTaken(UploadIntent $intent): bool
    {
        return $this->inner->insertUnlessKeyTaken($intent);
    }

    #[Override]
    public function findByKeyHash(string $organizationId, string $keyHash): ?UploadIntent
    {
        return $this->inner->findByKeyHash($organizationId, $keyHash);
    }

    #[Override]
    public function save(UploadIntent $intent): void
    {
        $this->inner->save($intent);
    }

    #[Override]
    public function delete(UploadIntent $intent): void
    {
        $this->inner->delete($intent);
    }

    #[Override]
    public function lockClaimSlots(string $actorId): void
    {
        $this->inner->lockClaimSlots($actorId);
    }

    #[Override]
    public function lockDeclareSlot(string $actorId): void
    {
        $this->inner->lockDeclareSlot($actorId);
    }

    #[Override]
    public function countLiveStreamingFor(string $organizationId, string $actorId, DateTimeImmutable $now): int
    {
        return $this->inner->countLiveStreamingFor($organizationId, $actorId, $now);
    }

    #[Override]
    public function countLiveStreaming(DateTimeImmutable $now): int
    {
        return $this->inner->countLiveStreaming($now);
    }

    #[Override]
    public function countLiveDeclaredFor(string $organizationId, string $actorId, DateTimeImmutable $now): int
    {
        return $this->inner->countLiveDeclaredFor($organizationId, $actorId, $now);
    }

    #[Override]
    public function deleteCommittedAmong(string $organizationId, array $ids, DateTimeImmutable $cutoff): int
    {
        return $this->inner->deleteCommittedAmong($organizationId, $ids, $cutoff);
    }

    #[Override]
    public function lockByScope(string $organizationId, string $scopeId): void
    {
        $this->inner->lockByScope($organizationId, $scopeId);
    }

    #[Override]
    public function anonymiseActor(string $subjectId): int
    {
        return $this->inner->anonymiseActor($subjectId);
    }
}

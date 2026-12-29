<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Documents\Document\Application;

use ArrayObject;
use DateTimeImmutable;
use Erpify\Documents\Document\Domain\Entity\UploadIntent;
use Erpify\Documents\Document\Domain\Repository\UploadIntentRepository;
use Erpify\Documents\Document\Domain\Upload\LiveStreams;
use Erpify\Documents\Document\Domain\Upload\UploadIntentState;
use Override;

/**
 * In-memory {@see UploadIntentRepository} for use-case tests; its clock is a field the test moves.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one port, one double
 */
final class InMemoryUploadIntentRepository implements UploadIntentRepository
{
    /** @var array<string, UploadIntent> */
    public array $intents = [];

    /** @var list<string> */
    public array $anonymisedSubjects = [];

    /** @var ArrayObject<int, string>|null shared with the other doubles when a test asserts statement order */
    public ?ArrayObject $journal = null;

    public DateTimeImmutable $clock;

    public function __construct(private readonly int $actorsRewritten = 0)
    {
        $this->clock = new DateTimeImmutable('@2000000000');
    }

    #[Override]
    public function now(): DateTimeImmutable
    {
        return $this->clock;
    }

    #[Override]
    public function insertUnlessKeyTaken(UploadIntent $intent): bool
    {
        $keyHash = $intent->keyHash();

        if (null !== $keyHash && $this->findByKeyHash($intent->organizationId(), $keyHash) instanceof UploadIntent) {
            return false;
        }

        $this->intents[$intent->id()] = $intent;

        return true;
    }

    #[Override]
    public function findByKeyHash(string $organizationId, string $keyHash): ?UploadIntent
    {
        foreach ($this->intents as $intent) {
            if ($intent->organizationId() === $organizationId && $intent->keyHash() === $keyHash) {
                return $intent;
            }
        }

        return null;
    }

    #[Override]
    public function lockForUpdate(string $organizationId, string $id): ?UploadIntent
    {
        $intent = $this->intents[$id] ?? null;

        return $intent?->organizationId() === $organizationId ? $intent : null;
    }

    #[Override]
    public function save(UploadIntent $intent): void
    {
        $this->intents[$intent->id()] = $intent;
    }

    #[Override]
    public function delete(UploadIntent $intent): void
    {
        unset($this->intents[$intent->id()]);
    }

    #[Override]
    public function lockClaimSlots(string $actorId): void
    {
    }

    #[Override]
    public function lockDeclareSlot(string $actorId): void
    {
    }

    #[Override]
    public function liveStreams(string $organizationId, string $actorId, DateTimeImmutable $now): LiveStreams
    {
        $live = \array_filter(
            $this->intents,
            static fn (UploadIntent $intent): bool => UploadIntentState::Streaming === $intent->effectiveState($now),
        );

        return new LiveStreams(
            \count(\array_filter($live, static fn (UploadIntent $intent): bool => $intent->actorId() === $actorId)),
            \count(\array_filter(
                $live,
                static fn (UploadIntent $intent): bool => $intent->organizationId() === $organizationId,
            )),
            \count($live),
        );
    }

    #[Override]
    public function countLiveDeclaredFor(string $organizationId, string $actorId, DateTimeImmutable $now): int
    {
        return \count(\array_filter(
            $this->intents,
            static fn (UploadIntent $intent): bool => $intent->organizationId() === $organizationId
                && $intent->actorId() === $actorId
                && UploadIntentState::Declared === $intent->effectiveState($now),
        ));
    }

    #[Override]
    public function deleteCommittedAmong(string $organizationId, array $ids, DateTimeImmutable $cutoff): int
    {
        return 0;
    }

    #[Override]
    public function lockByScope(string $organizationId, string $scopeId): void
    {
        $this->journal?->append('lock-intent-by-scope');
    }

    #[Override]
    public function anonymiseActor(string $subjectId, ?string $organizationId = null): int
    {
        $this->anonymisedSubjects[] = $subjectId;
        $this->journal?->append('upload_intent');

        return $this->actorsRewritten;
    }
}

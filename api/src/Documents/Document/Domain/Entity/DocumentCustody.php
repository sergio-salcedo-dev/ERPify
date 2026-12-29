<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Domain\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Erpify\Documents\Document\Domain\CustodyEvent;
use Erpify\Documents\Document\Domain\ErasedPersonMarker;
use Erpify\Documents\Document\Domain\Erasure\ErasureReason;
use Erpify\Documents\Document\Domain\Erasure\ErasureSystemReason;
use Erpify\Documents\Document\Domain\Scanning\RescanReason;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Privacy\Domain\PersonSubjectReference;
use Erpify\Shared\Uuid\Domain\Uuid;
use InvalidArgumentException;

/**
 * One row of a document's custody trail: a fact that happened to the document, who caused it and when.
 *
 * **Append-only after insert, and the only exception is the actor.** `readOnly: true` makes the ORM emit no
 * `UPDATE` for it, no code path removes a row, and the single statement that ever rewrites one is the actor
 * anonymisation run by a person's erasure (`DoctrineDocumentCustodyRepository::anonymiseActor()`), which writes
 * {@see ErasedPersonMarker::UUID}. `make php.lint.document-custody` holds
 * that set closed. Custody is therefore no longer absolutely append-only, and is not claimed cryptographically
 * immutable (`docs/adr/documents-custody-log.md`).
 *
 * A NULL actor is the system. It is NULL for the scan's own facts (the first claim, every verdict, the cap sweep)
 * and for the erasure a restore replay or the completion sweep finishes, and never for an operator decision, which
 * names the operator.
 *
 * `seq` numbers a document's rows from 1 with no gap among committed rows; it is computed under the lock on
 * the document row and `UNIQUE (document_id, seq)` is the second defence. Rows are never deleted: the foreign
 * key to `document` has no cascade, and a document is erased by changing its state, never by deleting it.
 *
 * It maps itself rather than extending `AggregateRoot`, for the reason `Image` does: that base collects
 * domain events this log never records and forces an `updated_at` a row that is never updated cannot have.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'document_custody')]
#[ORM\UniqueConstraint(name: self::SEQUENCE_CONSTRAINT, columns: ['document_id', 'seq'])]
#[ORM\Index(name: 'idx_document_custody_actor_id', columns: ['actor_id'])]
#[ORM\Index(name: 'idx_document_custody_organization_document', columns: ['organization_id', 'document_id'])]
final readonly class DocumentCustody
{
    /**
     * Named so a violation is classified by NAME: this one is a lost race and is retried, whereas the
     * document table's idempotency constraint is a conflict and is not.
     */
    public const string SEQUENCE_CONSTRAINT = 'uniq_document_custody_document_seq';

    /**
     * Microsecond precision through the project's own `datetimetz_immutable` type, so two rows of one
     * document filed in the same second still carry distinguishable stamps.
     */
    #[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    private function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::GUID)]
        private string $id,
        /** The organization of the document, copied from its row. */
        #[ORM\Column(name: 'organization_id', type: Types::GUID)]
        private string $organizationId,
        #[ORM\Column(name: 'document_id', type: Types::GUID)]
        private string $documentId,
        #[ORM\Column(type: Types::INTEGER)]
        private int $seq,
        #[ORM\Column(length: 32, enumType: CustodyEvent::class)]
        private CustodyEvent $event,
        #[ORM\Column(name: 'actor_id', type: Types::GUID, nullable: true)]
        #[PersonSubjectReference(erasedBy: 'src/Documents/Document/Application/PurgeUserDocumentReferences.php')]
        private ?string $actorId,
        /** Why an operator reopened a scan or a document was erased; NULL for every other fact. */
        #[ORM\Column(length: 64, nullable: true)]
        private ?string $reason = null,
    ) {
        Uuid::ensure($this->id);
        Uuid::ensure($this->organizationId);
        Uuid::ensure($this->documentId);

        if (null !== $this->actorId) {
            Uuid::ensure($this->actorId);
        }

        if (ErasedPersonMarker::UUID === $this->actorId) {
            throw new InvalidArgumentException('The erased-person marker is written by the erasure, never recorded.');
        }

        if ($this->seq < 1) {
            throw new InvalidArgumentException('A custody sequence number starts at 1.');
        }

        $this->ensureActorAndReasonFitTheEvent();

        $this->createdAt = SystemClock::now();
    }

    /**
     * @param string|null $actorId the person who caused the fact, or NULL when the system did (a scan claim, a
     *                             verdict, the cap sweep); an operator decision always names the operator
     */
    public static function record(
        string $id,
        string $organizationId,
        string $documentId,
        int $seq,
        CustodyEvent $event,
        ?string $actorId,
        ?string $reason = null,
    ): self {
        return new self($id, $organizationId, $documentId, $seq, $event, $actorId, $reason);
    }

    public function id(): string
    {
        return $this->id;
    }

    public function organizationId(): string
    {
        return $this->organizationId;
    }

    public function documentId(): string
    {
        return $this->documentId;
    }

    public function seq(): int
    {
        return $this->seq;
    }

    public function event(): CustodyEvent
    {
        return $this->event;
    }

    public function reason(): ?string
    {
        return $this->reason;
    }

    public function actorId(): ?string
    {
        return $this->actorId;
    }

    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * The one point every row passes: the scan's own facts are the system's (NULL actor, never a person), an operator
     * decision names the operator and carries a reason from the closed list, and no other fact carries a reason.
     * An erasure is either an operator's (an {@see ErasureReason} and the operator) or the system's (an
     * {@see ErasureSystemReason} and NULL): the two vocabularies never mix, so the reason alone says which it was.
     */
    private function ensureActorAndReasonFitTheEvent(): void
    {
        $bySystem = \in_array($this->event, [
            CustodyEvent::ScanClaimed,
            CustodyEvent::ScanReady,
            CustodyEvent::ScanQuarantined,
            CustodyEvent::ScanFailed,
        ], true);

        if ($bySystem && null !== $this->actorId) {
            throw new InvalidArgumentException("A scan fact is the system's and names no actor.");
        }

        if (CustodyEvent::Erased === $this->event) {
            $this->ensureErasureFits();

            return;
        }

        if (CustodyEvent::RescanRequested === $this->event) {
            if (null === $this->actorId) {
                throw new InvalidArgumentException('An operator decision names the operator.');
            }

            if (null === $this->reason || null === RescanReason::tryFrom($this->reason)) {
                throw new InvalidArgumentException('A re-scan carries a reason from the closed list.');
            }

            return;
        }

        if (null !== $this->reason) {
            throw new InvalidArgumentException('Only a re-scan or an erasure carries a reason.');
        }
    }

    private function ensureErasureFits(): void
    {
        $operator = null === $this->reason ? null : ErasureReason::tryFrom($this->reason);
        $system = null === $this->reason ? null : ErasureSystemReason::tryFrom($this->reason);

        if (!$operator instanceof ErasureReason && !$system instanceof ErasureSystemReason) {
            throw new InvalidArgumentException('An erasure carries a reason from exactly one closed list.');
        }

        if ($operator instanceof ErasureReason && null === $this->actorId) {
            throw new InvalidArgumentException('An operator erasure names the operator.');
        }

        if ($system instanceof ErasureSystemReason && null !== $this->actorId) {
            throw new InvalidArgumentException("A system erasure is the system's and names no actor.");
        }
    }
}

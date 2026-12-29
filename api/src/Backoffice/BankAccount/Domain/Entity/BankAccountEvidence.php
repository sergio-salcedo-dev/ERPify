<?php

declare(strict_types=1);

namespace Erpify\Backoffice\BankAccount\Domain\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Erpify\Backoffice\BankAccount\Domain\Enum\EvidenceKind;
use Erpify\Shared\Audit\Domain\AuditedEntity;
use Erpify\Shared\Audit\Domain\AuditResource;
use Erpify\Shared\Audit\Domain\AuditWriteOperation;
use Erpify\Shared\Audit\Domain\SealedUnderOwnerScope;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Privacy\Domain\PersonalData;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * A document of the Documents context attached to a bank account as evidence, referenced by id on both sides: no
 * object graph crosses either module boundary, and the two foreign keys (to `bank_account` and to `document`, injected
 * by schema listeners, without cascade and not deferrable) are what keep a link from outliving either end.
 *
 * Outside the `BankAccount` aggregate on purpose: the account enforces no invariant over its set of evidence (no
 * count, no uniqueness of kind), so a collection on the aggregate would buy nothing but loading it. The one rule over
 * links — a document is the evidence of at most one account — is the table's `UNIQUE (document_id)`: a certificate
 * proves one account, and a document shared by two would be erased for both by an erasure decided for one. A real set
 * invariant on the account would reopen this as a child entity of the aggregate.
 *
 * A link pins the exact document attached, never its series: evidence is the original that was supplied, so a newer
 * version is attached on its own.
 *
 * Holds no person's id: who attached it is the audit row's actor, not a column (an `attached_by` would be a person
 * reference with an erasure owner to name). No domain event: nothing consumes one yet.
 *
 * Permanent: a link never changes account and nothing removes one on its own. It leaves only with its account's
 * deletion or its holder's erasure, and both refuse while its document is live. Any other way out would let an account
 * be deleted, or its holder erased, while the certificate proving it stayed filed elsewhere or linked to nothing. A
 * document filed by mistake is erased (reason `uploaded_in_error`, recorded in its custody), and the right original is
 * filed again. The class says so structurally: every field is `readonly` and the mapping is `readOnly`, so the
 * ORM never writes a change to a link it holds.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'bank_account_evidence')]
#[ORM\Index(name: 'idx_bank_account_evidence_organization_account', columns: ['organization_id', 'bank_account_id'])]
#[ORM\UniqueConstraint(name: self::DOCUMENT_CONSTRAINT, columns: ['document_id'])]
final readonly class BankAccountEvidence implements AuditedEntity, SealedUnderOwnerScope
{
    public const string DOCUMENT_CONSTRAINT = 'uniq_bank_account_evidence_document';

    #[ORM\Id]
    #[ORM\Column(type: Types::GUID, unique: true)]
    private string $id;

    /**
     * The organization of the account it is evidence of, which the foreign key to that account holds it to.
     */
    #[ORM\Column(name: 'organization_id', type: Types::GUID)]
    private string $organizationId;

    #[ORM\Column(name: 'bank_account_id', type: Types::GUID)]
    private string $bankAccountId;

    /**
     * Personal data of the account's holder, sealed in the audit trail under the ACCOUNT's scope
     * ({@see auditSealingOwner()}): which document proves a person's account is about that person, and the holder's
     * erasure — which destroys the account's key — must shred it too. Not a person reference: it names a document.
     */
    #[ORM\Column(name: 'document_id', type: Types::GUID)]
    #[PersonalData]
    private string $documentId;

    #[ORM\Column(name: 'attached_at', type: Types::DATETIMETZ_IMMUTABLE)]
    private DateTimeImmutable $attachedAt;

    private function __construct(
        string $id,
        string $organizationId,
        string $bankAccountId,
        string $documentId,
        #[ORM\Column(type: Types::TEXT, enumType: EvidenceKind::class)]
        private EvidenceKind $kind,
    ) {
        Uuid::ensure($id);
        Uuid::ensure($organizationId);
        Uuid::ensure($bankAccountId);
        Uuid::ensure($documentId);

        // Stored in the canonical (lower-case) spelling: the UNIQUE compares the column's text, so an upper-cased id
        // would otherwise be a second link to the same document.
        $this->id = \strtolower($id);
        $this->organizationId = \strtolower($organizationId);
        $this->bankAccountId = \strtolower($bankAccountId);
        $this->documentId = \strtolower($documentId);
        $this->attachedAt = SystemClock::now();
    }

    public static function attach(
        string $id,
        string $organizationId,
        string $bankAccountId,
        string $documentId,
        EvidenceKind $kind,
    ): self {
        return new self($id, $organizationId, $bankAccountId, $documentId, $kind);
    }

    public function id(): string
    {
        return $this->id;
    }

    public function organizationId(): string
    {
        return $this->organizationId;
    }

    public function bankAccountId(): string
    {
        return $this->bankAccountId;
    }

    public function documentId(): string
    {
        return $this->documentId;
    }

    public function kind(): EvidenceKind
    {
        return $this->kind;
    }

    public function attachedAt(): DateTimeImmutable
    {
        return $this->attachedAt;
    }

    public function auditResource(): AuditResource
    {
        return AuditResource::of('BankAccountEvidence', $this->id);
    }

    public function auditSealingOwner(): AuditResource
    {
        return AuditResource::of('BankAccount', $this->bankAccountId);
    }

    public function auditAction(AuditWriteOperation $operation): string
    {
        return match ($operation) {
            AuditWriteOperation::CREATED => 'BANK_ACCOUNT_EVIDENCE_CREATED',
            AuditWriteOperation::UPDATED => 'BANK_ACCOUNT_EVIDENCE_UPDATED',
            AuditWriteOperation::DELETED => 'BANK_ACCOUNT_EVIDENCE_DELETED',
        };
    }
}

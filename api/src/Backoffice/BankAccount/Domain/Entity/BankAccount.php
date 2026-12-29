<?php

declare(strict_types=1);

namespace Erpify\Backoffice\BankAccount\Domain\Entity;

use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Erpify\Backoffice\BankAccount\Domain\Enum\BankAccountStatus;
use Erpify\Backoffice\BankAccount\Domain\Event\BankAccountCreatedDomainEvent;
use Erpify\Backoffice\BankAccount\Domain\Event\BankAccountDeletedDomainEvent;
use Erpify\Backoffice\BankAccount\Domain\Event\BankAccountSnapshot;
use Erpify\Backoffice\BankAccount\Domain\Event\BankAccountStatusChangedDomainEvent;
use Erpify\Backoffice\BankAccount\Domain\Event\BankAccountUpdatedDomainEvent;
use Erpify\Backoffice\BankAccount\Domain\Exception\BankAccountNotClosedException;
use Erpify\Backoffice\BankAccount\Domain\Iban;
use Erpify\Shared\Audit\Domain\AuditedEntity;
use Erpify\Shared\Audit\Domain\AuditResource;
use Erpify\Shared\Audit\Domain\AuditWriteOperation;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Kernel\Domain\Aggregate\AggregateRoot;
use Erpify\Shared\Kernel\Domain\Enum\Currency;
use Erpify\Shared\Kernel\Domain\ValueObject\NormalizedText;
use Erpify\Shared\Privacy\Domain\PersonalData;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Shared\Validation\Infrastructure\EnumType;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A rich aggregate whose collaborators are inherent to its responsibilities — persistence/validation
 * metadata, four domain events, a status lifecycle, the audit contract and per-field PII classification —
 * rather than a design smell, so its object coupling is deliberately allowed above the default threshold.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[ORM\Entity]
#[ORM\Table(name: 'bank_account')]
#[ORM\Index(name: 'idx_bank_account_organization_bank', columns: ['organization_id', 'bank_id'])]
#[ORM\Index(name: 'idx_bank_account_organization_holder_name_id', columns: ['organization_id', 'holder_name', 'id'])]
#[ORM\Index(name: 'idx_bank_account_organization_created_at_id', columns: ['organization_id', 'created_at', 'id'])]
#[ORM\Index(name: 'idx_bank_account_organization_updated_at_id', columns: ['organization_id', 'updated_at', 'id'])]
#[ORM\UniqueConstraint(name: self::IBAN_CONSTRAINT, columns: ['organization_id', 'iban'])]
#[ORM\UniqueConstraint(name: 'uniq_bank_account_organization_id', columns: ['organization_id', 'id'])]
#[UniqueEntity(fields: ['organizationId', 'iban'], message: 'This IBAN is already in use.', errorPath: 'iban')]
final class BankAccount extends AggregateRoot implements AuditedEntity
{
    public const string IBAN_CONSTRAINT = 'uniq_bank_account_organization_iban';

    /**
     * Accent- and case-folded twin of `holderName` ({@see NormalizedText::normalize()}): the column the
     * `contains` filter matches. Not unique — two holders may share a name.
     *
     * Personal data like the name it folds: the change capture diffs every mapped field, so an unclassified
     * twin would land in `audit_log` in clear. `TEXT` because folding can lengthen a name ("ß" -> "ss"). The
     * default exists for writers that do not name the column, such as an image predating it.
     */
    #[ORM\Column(type: Types::TEXT, options: ['default' => ''])]
    #[PersonalData]
    private string $holderNameNormalized;

    private function __construct(
        string $id,
        /**
         * The organization the account belongs to, its bank's, for as long as it exists: an account is never moved to
         * another one.
         */
        #[ORM\Column(name: 'organization_id', type: Types::GUID)]
        private readonly string $organizationId,
        #[ORM\Column(name: 'bank_id', type: Types::GUID)]
        #[Assert\NotBlank]
        #[Assert\Uuid]
        private string $bankId,
        #[ORM\Column(length: 255)]
        #[Assert\NotBlank]
        #[Assert\Length(max: 255)]
        #[PersonalData]
        private string $holderName,
        /**
         * Stored canonicalized: upper-case, no whitespace (see {@see canonicalizeIban()}). Unique within the
         * organization, and compared directly — no separate normalized half needed.
         *
         * IBANs are ASCII-only by specification (ISO 13616). An IBAN is composed of:
         * - 2-letter ISO country code (A–Z)
         * - 2 check digits (0–9)
         * - BBAN — alphanumeric, A–Z / 0–9
         */
        #[ORM\Column(length: 34)]
        #[Assert\NotBlank]
        #[Assert\Iban]
        #[Assert\Length(max: 34)]
        #[PersonalData]
        private string $iban,
        /**
         * Stored canonicalized like the IBAN beside it (see {@see canonicalizeBic()}). The width is
         * asserted here rather than left to {@see Assert\Bic}'s 8-or-11 rule alone: that rule holds
         * only while the canonicalizer strips exactly what the constraint strips, and the two are
         * separate literals. If they ever drift apart, this is what answers 422 instead of the column
         * answering 500.
         *
         * The default `ibanMessage` interpolates the IBAN it was compared against, and this one is
         * `#[PersonalData]`. That message is rendered into `ValidationFailedException::getMessage()`,
         * which reaches both the HTTP violation list and the error log — so the default spells a
         * person's bank account into a file no erasure path touches. The country is what failed; the
         * account number adds nothing the caller does not already hold.
         */
        #[ORM\Column(length: 11, nullable: true)]
        #[Assert\Bic(ibanPropertyPath: 'iban', ibanMessage: 'The BIC does not match the IBAN country.')]
        #[Assert\Length(max: 11)]
        private ?string $bic,
        #[ORM\Column(length: 100, nullable: true)]
        #[Assert\Length(max: 100)]
        #[PersonalData]
        private ?string $alias,
        #[ORM\Column(length: 3, enumType: Currency::class)]
        #[EnumType(Currency::class)]
        private Currency $currency,
        #[ORM\Column(type: Types::TEXT, enumType: BankAccountStatus::class)]
        #[EnumType(BankAccountStatus::class)]
        private BankAccountStatus $status,
    ) {
        parent::__construct();

        $this->id = $id;
        $this->holderNameNormalized = NormalizedText::normalize($holderName);
    }

    /**
     * Every account is born `ACTIVE`. Any other status is a transition, reached through {@see changeStatus()},
     * which is the one place a {@see BankAccountStatusChangedDomainEvent} carrying the from/to pair is recorded:
     * an account born `INACTIVE` or `CLOSED` would be a transition no consumer of that event ever sees, and no
     * production caller needs one — the creation request carries no status.
     */
    public static function create(
        string $id,
        string $organizationId,
        string $bankId,
        string $holderName,
        string $iban,
        ?string $bic = null,
        ?string $alias = null,
        Currency $currency = Currency::EUR,
    ): self {
        Uuid::ensure($organizationId);
        Uuid::ensure($bankId);

        $account = new self(
            $id,
            $organizationId,
            $bankId,
            $holderName,
            self::canonicalizeIban($iban),
            self::canonicalizeBic($bic),
            $alias,
            $currency,
            BankAccountStatus::ACTIVE,
        );

        $account->record((new BankAccountCreatedDomainEvent(
            $id,
            $account->snapshot($account->createdAt->format(DateTimeInterface::ATOM)),
            null,
            $account->createdAt,
        ))->ofOrganization($organizationId));

        return $account;
    }

    /**
     * Re-canonicalizes the IBAN and upper-cases the BIC exactly as {@see create()} does, so an edited
     * account stores the same canonical forms as a freshly created one. An edit that canonicalizes to
     * the state already stored is a no-op — nothing mutates, `updatedAt` stands and nothing is
     * recorded — so a redundant PUT stays idempotent. Otherwise records an updated event whose
     * PII-free snapshot reflects the new state and bumped `updatedAt`.
     */
    public function update(
        string $holderName,
        string $iban,
        ?string $bic,
        ?string $alias,
        Currency $currency,
    ): void {
        $canonicalIban = self::canonicalizeIban($iban);
        $canonicalBic = self::canonicalizeBic($bic);

        if ($this->alreadyStores($holderName, $canonicalIban, $canonicalBic, $alias, $currency)) {
            return;
        }

        $this->holderName = $holderName;
        $this->holderNameNormalized = NormalizedText::normalize($holderName);
        $this->iban = $canonicalIban;
        $this->bic = $canonicalBic;
        $this->alias = $alias;
        $this->currency = $currency;

        $now = SystemClock::now();
        $this->updatedAt = $now;

        $this->record((new BankAccountUpdatedDomainEvent(
            $this->id(),
            $this->snapshot($now->format(DateTimeInterface::ATOM)),
            null,
            $now,
        ))->ofOrganization($this->organizationId));
    }

    /**
     * @throws BankAccountNotClosedException when the account is not in the terminal CLOSED state
     */
    public function delete(): void
    {
        if (BankAccountStatus::CLOSED !== $this->status) {
            throw BankAccountNotClosedException::withId($this->id());
        }

        $this->record((new BankAccountDeletedDomainEvent(
            $this->id(),
            $this->snapshot($this->updatedAt->format(DateTimeInterface::ATOM)),
            null,
            SystemClock::now(),
        ))->ofOrganization($this->organizationId));
    }

    /**
     * Transitions the lifecycle status. Transitions are unrestricted (any status to any other); a
     * transition to the current status is a no-op and records nothing, so a redundant PATCH stays
     * idempotent. Records a dedicated {@see BankAccountStatusChangedDomainEvent} carrying the from/to
     * pair, distinct from a descriptive {@see update()}.
     */
    public function changeStatus(BankAccountStatus $newStatus): void
    {
        if ($newStatus === $this->status) {
            return;
        }

        $previousStatus = $this->status;
        $this->status = $newStatus;
        $this->updatedAt = SystemClock::now();

        $this->record((new BankAccountStatusChangedDomainEvent(
            $this->id(),
            $this->bankId,
            $previousStatus->value,
            $newStatus->value,
            null,
            $this->updatedAt,
        ))->ofOrganization($this->organizationId));
    }

    public function getOrganizationId(): string
    {
        return $this->organizationId;
    }

    public function getBankId(): string
    {
        return $this->bankId;
    }

    public function getIban(): string
    {
        return $this->iban;
    }

    public function getHolderName(): string
    {
        return $this->holderName;
    }

    /**
     * Read accessor for the accent-folded, lower-cased holder name the `holderName` filter matches. It is never
     * mapped to a resource: the wire carries the name as typed.
     */
    public function getHolderNameNormalized(): string
    {
        return $this->holderNameNormalized;
    }

    public function getAlias(): ?string
    {
        return $this->alias;
    }

    public function getCurrency(): Currency
    {
        return $this->currency;
    }

    public function getBic(): ?string
    {
        return $this->bic;
    }

    public function getStatus(): BankAccountStatus
    {
        return $this->status;
    }

    public function auditResource(): AuditResource
    {
        return AuditResource::of('BankAccount', $this->id());
    }

    public function auditAction(AuditWriteOperation $operation): string
    {
        return match ($operation) {
            AuditWriteOperation::CREATED => 'BANK_ACCOUNT_CREATED',
            AuditWriteOperation::UPDATED => 'BANK_ACCOUNT_UPDATED',
            AuditWriteOperation::DELETED => 'BANK_ACCOUNT_DELETED',
        };
    }

    /**
     * Equality of the state the aggregate would persist, never of the raw arguments: `iban` and `bic`
     * arrive canonicalized, `alias` deliberately does not — it is a nullable column with no
     * normalization anywhere, so `''` and `null` are two different stored states.
     */
    private function alreadyStores(
        string $holderName,
        string $canonicalIban,
        ?string $canonicalBic,
        ?string $alias,
        Currency $currency,
    ): bool {
        return [$this->holderName, $this->iban, $this->bic, $this->alias, $this->currency]
            === [$holderName, $canonicalIban, $canonicalBic, $alias, $currency];
    }

    private static function canonicalizeIban(string $iban): string
    {
        return Iban::canonicalize($iban);
    }

    /**
     * Spaces go first because {@see Assert\Bic} strips them before it validates, so a grouped
     * "DEUT DEFF" is accepted at the edge and must not then persist with the space inside.
     *
     * An absent BIC is the empty value `null`: an empty string from a direct API caller (the
     * {@see Assert\Bic} constraint skips empty input) would otherwise persist as `''` and surface as
     * `bic: ""` instead of `null`. The check runs after stripping, so a BIC of nothing but spaces is
     * the same absence rather than a blank string.
     */
    private static function canonicalizeBic(?string $bic): ?string
    {
        $canonical = \str_replace(' ', '', $bic ?? '');

        if ('' === $canonical) {
            return null;
        }

        return \strtoupper($canonical);
    }

    private function snapshot(string $updatedAt): BankAccountSnapshot
    {
        return new BankAccountSnapshot(
            $this->bankId,
            $this->status->value,
            $this->createdAt->format(DateTimeInterface::ATOM),
            $updatedAt,
        );
    }
}

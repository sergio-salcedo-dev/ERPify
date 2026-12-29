<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Bank\Domain\Entity;

use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Erpify\Backoffice\Bank\Domain\Event\BankCreatedDomainEvent;
use Erpify\Backoffice\Bank\Domain\Event\BankDeletedDomainEvent;
use Erpify\Backoffice\Bank\Domain\Event\BankSnapshot;
use Erpify\Backoffice\Bank\Domain\Event\BankUpdatedDomainEvent;
use Erpify\Shared\Audit\Domain\AuditedEntity;
use Erpify\Shared\Audit\Domain\AuditResource;
use Erpify\Shared\Audit\Domain\AuditWriteOperation;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Kernel\Domain\Aggregate\AggregateRoot;
use Erpify\Shared\Kernel\Domain\ValueObject\NormalizedText;
use Erpify\Shared\Uuid\Domain\Uuid;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[ORM\Entity]
#[ORM\Table(name: 'bank')]
#[ORM\Index(name: 'idx_bank_organization_created_at_id', columns: ['organization_id', 'created_at', 'id'])]
#[ORM\Index(name: 'idx_bank_organization_updated_at_id', columns: ['organization_id', 'updated_at', 'id'])]
#[ORM\UniqueConstraint(name: 'uniq_bank_organization_id', columns: ['organization_id', 'id'])]
#[ORM\UniqueConstraint(name: self::NAME_CONSTRAINT, columns: ['organization_id', 'name_normalized'])]
#[ORM\UniqueConstraint(name: self::SHORT_NAME_CONSTRAINT, columns: ['organization_id', 'short_name'])]
#[UniqueEntity(
    fields: ['organizationId', 'nameNormalized'],
    message: 'This bank name is already in use.',
    errorPath: 'name',
)]
#[UniqueEntity(
    fields: ['organizationId', 'shortName'],
    message: 'This code is already in use.',
    errorPath: 'shortName',
)]
final class Bank extends AggregateRoot implements AuditedEntity
{
    public const string NAME_CONSTRAINT = 'uniq_bank_organization_name_normalized';

    public const string SHORT_NAME_CONSTRAINT = 'uniq_bank_organization_short_name';

    /**
     * Validation limit for the bank name. It matches the default `VARCHAR(255)`
     * length of the `name` / `nameNormalized` columns, so an over-long
     * normalized name is rejected as a clean violation instead of overflowing
     * the column at INSERT time.
     */
    private const int MAX_NAME_LENGTH = 255;

    /**
     * The opaque id of the logo `Shared/Images` serves, never a reference to its row: no `ManyToOne` and no
     * foreign key, so a bank and its image live and die by their own protocols. It is changed only through
     * {@see changeLogo()}, and no clone path of this aggregate copies it.
     */
    #[ORM\Column(name: 'logo_image_id', type: Types::GUID, nullable: true)]
    private ?string $logoImageId = null;

    private function __construct(
        string $id,
        /**
         * The organization the bank belongs to, for as long as it exists: a bank is never moved to another one.
         */
        #[ORM\Column(name: 'organization_id', type: Types::GUID)]
        private readonly string $organizationId,
        #[ORM\Column]
        #[Assert\NotBlank]
        #[Assert\Length(max: self::MAX_NAME_LENGTH)]
        private string $name,
        /**
         * Byte-wise collation (`C`): the keyset cursor and the uniqueness check compare bytes, not locale
         * order. Declared on the mapping as well as in the migration because the schema comparator compares
         * collation, so a mapping without it makes `make db.diff` generate the revert.
         */
        #[ORM\Column(options: ['collation' => 'C'])]
        private string $nameNormalized,
        /**
         * Stored canonicalized: upper-case ASCII (no diacritics) via
         * {@see NormalizedText::toAsciiUpper()}. Comparisons / uniqueness use
         * the raw column directly — no separate normalized half needed. Byte-wise
         * collation for the same reason as `$nameNormalized`.
         */
        #[ORM\Column(length: 50, options: ['collation' => 'C'])]
        #[Assert\NotBlank]
        #[Assert\Length(max: 50)]
        private string $shortName,
    ) {
        parent::__construct();

        $this->id = $id;
    }

    public static function create(
        string $id,
        string $organizationId,
        string $name,
        string $shortName,
    ): self {
        Uuid::ensure($organizationId);

        $normalizedText = NormalizedText::from($name);

        $bank = new self(
            $id,
            $organizationId,
            $normalizedText->display,
            $normalizedText->normalized,
            NormalizedText::toAsciiUpper($shortName),
        );

        $createdAt = $bank->createdAt->format(DateTimeInterface::ATOM);

        $bank->record((new BankCreatedDomainEvent(
            $id,
            new BankSnapshot(
                $bank->name,
                $bank->shortName,
                $createdAt,
                $createdAt,
            ),
            null,
            $bank->createdAt,
        ))->ofOrganization($organizationId));

        return $bank;
    }

    public function getOrganizationId(): string
    {
        return $this->organizationId;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Read accessor for the accent-folded, lower-cased name. It exists so the keyset paginator can
     * read the order-by column when the list is sorted by `name`, which maps to the indexed
     * `nameNormalized`.
     */
    public function getNameNormalized(): string
    {
        return $this->nameNormalized;
    }

    public function getShortName(): string
    {
        return $this->shortName;
    }

    public function getLogoImageId(): ?string
    {
        return $this->logoImageId;
    }

    public function auditResource(): AuditResource
    {
        return AuditResource::of('Bank', $this->id());
    }

    public function auditAction(AuditWriteOperation $operation): string
    {
        return match ($operation) {
            AuditWriteOperation::CREATED => 'BANK_CREATED',
            AuditWriteOperation::UPDATED => 'BANK_UPDATED',
            AuditWriteOperation::DELETED => 'BANK_DELETED',
        };
    }

    /**
     * A rename whose canonical forms match the ones already stored is a no-op — nothing mutates,
     * `updatedAt` stands and nothing is recorded — so a redundant PUT stays idempotent.
     */
    public function rename(string $name, string $shortName): void
    {
        $normalizedText = NormalizedText::from($name);
        $canonicalShortName = NormalizedText::toAsciiUpper($shortName);

        if ($this->alreadyStores($normalizedText, $canonicalShortName)) {
            return;
        }

        $this->name = $normalizedText->display;
        $this->nameNormalized = $normalizedText->normalized;
        $this->shortName = $canonicalShortName;
        $now = SystemClock::now();
        $this->updatedAt = $now;

        $this->record((new BankUpdatedDomainEvent(
            $this->id(),
            new BankSnapshot(
                $this->name,
                $this->shortName,
                $this->createdAt->format(DateTimeInterface::ATOM),
                $now->format(DateTimeInterface::ATOM),
            ),
            null,
            $now,
        ))->ofOrganization($this->organizationId));
    }

    /**
     * A decision, not a business event: nothing is recorded and {@see BankSnapshot} stays as it is, because the
     * audit diff already carries the change (`logoImageId` and `updatedAt` land in the `BANK_UPDATED` row) and the
     * release of the replaced image is its own queued request. Holding the id it already holds is a no-op that
     * bumps nothing, so a repeated write stays idempotent.
     */
    public function changeLogo(?string $logoImageId): void
    {
        if ($this->logoImageId === $logoImageId) {
            return;
        }

        $this->logoImageId = $logoImageId;
        $this->updatedAt = SystemClock::now();
    }

    public function delete(): void
    {
        $this->record(
            (new BankDeletedDomainEvent($this->id(), null, SystemClock::now()))->ofOrganization($this->organizationId),
        );
    }

    /**
     * The `nameNormalized` column stores the accent-folded, lower-cased
     * form of the name (e.g. "Æ" -> "ae", "ß" -> "ss"), which can be longer than
     * what the user typed. The {@see Assert\Length} on `$name` only bounds the raw
     * value, so a name within the limit can still fold to an over-long normalized
     * twin and overflow the column. Reject it here as a clean violation on `name`
     * rather than letting the INSERT raise a database "value too long" 500. Skip
     * when the raw name already breached the limit so a single over-long name
     * yields one violation, not two.
     */
    #[Assert\Callback]
    public function validateNormalizedNameLength(ExecutionContextInterface $context): void
    {
        if (\mb_strlen($this->name) > self::MAX_NAME_LENGTH) {
            return;
        }

        if (\mb_strlen($this->nameNormalized) <= self::MAX_NAME_LENGTH) {
            return;
        }

        $context->buildViolation('The name must not exceed {{ limit }} characters.')
            ->setParameters(['{{ limit }}' => (string) self::MAX_NAME_LENGTH])
            ->atPath('name')
            ->addViolation()
        ;
    }

    /**
     * Equality of the three persisted columns against the forms a rename would write, never of the two
     * raw arguments — the display name is trimmed and the short name accent-folded to upper-case ASCII
     * first. Comparing the stored `nameNormalized` rather than re-deriving it from the display name is
     * what lets a rename repair a twin that an older normalization rule left out of step.
     */
    private function alreadyStores(NormalizedText $normalizedText, string $shortName): bool
    {
        return [$this->name, $this->nameNormalized, $this->shortName]
            === [$normalizedText->display, $normalizedText->normalized, $shortName];
    }
}

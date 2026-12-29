<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Erpify\Iam\Identity\Domain\Enum\AdministratorAlertKind;
use Erpify\Iam\Identity\Domain\NoticeRetryDelay;
use Erpify\Iam\Identity\Domain\OwedLockouts;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Kernel\Domain\Entity\Identifiable;
use Erpify\Shared\Privacy\Domain\PersonSubjectReference;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * One alert the other active administrators are owed about an identity, from the moment the act that owes it
 * commits until a delivery reached one of them. State-oriented by the owner's decision: the row is the obligation,
 * and its deletion is the discharge.
 *
 * **Written in the transaction of the act that owes it**, so the act and its obligation commit or roll back together:
 * the refusal that locks a second step, the administrative reset of an `ADMIN`'s factor, and the tick that finds an
 * administrator's sign-in locked. Nothing here depends on the factor's row surviving, so a disable, a reset or a
 * recovery code that removes or lifts the lock leaves the alert owed. Each row is one owed alert with an identity of
 * its own, so two acts in the same stored second are two rows rather than one reading as the other.
 *
 * **Retried, never dropped by a failure.** A delivery that reached nobody counts an attempt and moves
 * {@see $nextAttemptAt} back by {@see NoticeRetryDelay}. The row goes when a delivery reached someone, when nobody can
 * be told, and when its subject is erased.
 *
 * No `updated_at`: the instants the row holds say when what moves in it did. No domain event, for the reason
 * {@see TotpFactor} records none: an event would put a person's id into `event_store` for no reader. No foreign key to
 * `identity_user`, like every person reference in this schema.
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") the accessors of one snapshot
 */
#[ORM\Entity]
#[ORM\Table(name: 'identity_owed_administrator_alert')]
#[ORM\Index(name: 'idx_identity_owed_administrator_alert_user_id', columns: ['user_id'])]
#[ORM\Index(name: 'idx_identity_owed_administrator_alert_due', columns: ['next_attempt_at', 'id'])]
final class OwedAdministratorAlert
{
    use Identifiable;

    #[ORM\Column(name: 'user_id', type: Types::GUID)]
    #[PersonSubjectReference(erasedBy: 'src/Iam/Identity/Application/EraseIdentitySubject.php')]
    private string $userId;

    /**
     * The organization whose administrators are owed it, or `null` while nobody has worked out which: the refusal that
     * locks a second step does the same work for everybody, so it does not ask.
     */
    #[ORM\Column(name: 'organization_id', type: Types::GUID, nullable: true)]
    private ?string $organizationId;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'attempts', type: Types::INTEGER, options: ['default' => 0])]
    private int $attempts = 0;

    #[ORM\Column(name: 'next_attempt_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $nextAttemptAt;

    /** How many acts of its kind the alert stands for: several only for sign-in lockouts. */
    #[ORM\Column(name: 'occurrences', type: Types::INTEGER, options: ['default' => 1])]
    private int $occurrences = 1;

    /** When the latest of them happened, or `null` when that is not known. */
    #[ORM\Column(name: 'last_occurred_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $lastOccurredAt = null;

    /**
     * When an operator was last told the alert is overdue, or `null` if never. Written and read across every source at
     * once by {@see \Erpify\Iam\Identity\Domain\Repository\OverdueNoticeDirectory}; here it is only cleared.
     */
    #[ORM\Column(name: 'overdue_reported_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    // @phpstan-ignore property.onlyWritten, property.unusedType (one statement reads and writes every source's)
    private ?DateTimeImmutable $overdueReportedAt = null;

    private function __construct(
        string $userId,
        #[ORM\Column(name: 'kind', length: 32, enumType: AdministratorAlertKind::class)]
        private AdministratorAlertKind $kind,
        ?string $organizationId,
    ) {
        Uuid::ensure($userId);

        $this->id = Uuid::generate();
        $this->userId = \strtolower($userId);
        $this->organizationId = self::organization($organizationId);
        $this->createdAt = SystemClock::now();
        $this->nextAttemptAt = $this->createdAt;
    }

    /**
     * An alert of `$kind` about `$userId`, owed now and due at once, to the administrators of `$organizationId` or,
     * with none, to those of whichever organizations it turns out to concern.
     */
    public static function owe(AdministratorAlertKind $kind, string $userId, ?string $organizationId = null): self
    {
        return new self($userId, $kind, $organizationId);
    }

    /** One alert of a person's sign-in lockouts, owed now to the administrators of `$organizationId`. */
    public static function oweOfLockouts(string $userId, string $organizationId, OwedLockouts $lockouts): self
    {
        $alert = new self($userId, AdministratorAlertKind::SignInLock, $organizationId);
        $alert->occurrences = $lockouts->count;
        $alert->lastOccurredAt = $lockouts->latestAt;

        return $alert;
    }

    /** Says which organization is owed it, once that is known. */
    public function oweTo(string $organizationId): void
    {
        $this->organizationId = self::organization($organizationId);
    }

    /**
     * Counts a delivery that reached no administrator at `$now`, and puts the next one off.
     */
    public function recordFailedDelivery(DateTimeImmutable $now): void
    {
        ++$this->attempts;

        $this->nextAttemptAt = NoticeRetryDelay::after($this->attempts, $now);
    }

    /**
     * Adds lockouts to an alert that has reached nobody yet, so an outage of days is one mail and not one for each
     * wait. It has been owed since the first of them, so {@see $createdAt} stays.
     */
    public function fold(OwedLockouts $lockouts): void
    {
        $this->occurrences += $lockouts->count;
        $this->lastOccurredAt = $lockouts->latestAt;
    }

    /**
     * Takes off the `$told` acts a delivery reported at `$now` and answers whether that was all of them. Any left were
     * folded in while the mail was in flight, so nobody has read about them: they are owed as of `$now`, due at once.
     */
    public function discharge(int $told, DateTimeImmutable $now): bool
    {
        if ($this->occurrences <= $told) {
            return true;
        }

        $this->occurrences -= $told;
        $this->createdAt = $now;
        $this->attempts = 0;
        $this->nextAttemptAt = $now;
        $this->overdueReportedAt = null;

        return false;
    }

    public function userId(): string
    {
        return $this->userId;
    }

    public function organizationId(): ?string
    {
        return $this->organizationId;
    }

    public function kind(): AdministratorAlertKind
    {
        return $this->kind;
    }

    public function attempts(): int
    {
        return $this->attempts;
    }

    public function occurrences(): int
    {
        return $this->occurrences;
    }

    public function lastOccurredAt(): ?DateTimeImmutable
    {
        return $this->lastOccurredAt;
    }

    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function nextAttemptAt(): DateTimeImmutable
    {
        return $this->nextAttemptAt;
    }

    private static function organization(?string $organizationId): ?string
    {
        if (null === $organizationId) {
            return null;
        }

        Uuid::ensure($organizationId);

        return \strtolower($organizationId);
    }
}

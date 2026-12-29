<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain\Entity;

use DateInterval;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Erpify\Iam\Identity\Domain\Enum\AdministratorAlertKind;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Kernel\Domain\Entity\Identifiable;
use Erpify\Shared\Privacy\Domain\PersonSubjectReference;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * One alert the other active administrators are owed about an identity, from the moment the act that owes it
 * commits until a delivery reached one of them. State-oriented by the owner's decision: the row is the obligation,
 * and its deletion is the discharge.
 *
 * **Written in the transaction of the act that owes it**, so the act and its obligation commit or roll back
 * together: the refusal that locks a second step, the administrative reset of an `ADMIN`'s factor, and the tick that
 * finds an administrator's sign-in locked. Nothing
 * here depends on the factor's row surviving, so a disable, a reset or a recovery code that removes or lifts the
 * lock leaves the alert owed. Each row is one owed alert with an identity of its own, so two acts in the same
 * stored second are two rows rather than one reading as the other.
 *
 * **Retried, never dropped by a failure.** A delivery that reached nobody counts an attempt and moves
 * {@see $nextAttemptAt} back by {@see RETRY_DELAY_SECONDS} doubled per attempt up to
 * {@see MAX_RETRY_DELAY_SECONDS}, so a dead mailer costs one delivery per row per backoff step instead of one per
 * tick. The row goes when a delivery reached
 * someone, when nobody can be told, and when its subject is erased.
 *
 * No `updated_at`: {@see $attempts} and {@see $nextAttemptAt} are the only state that moves, and they say when. No
 * domain event, for the reason {@see TotpFactor} records none: an event would put a person's id into `event_store`
 * for no reader. No foreign key to `identity_user`, like every person reference in this schema.
 */
#[ORM\Entity]
#[ORM\Table(name: 'identity_owed_administrator_alert')]
#[ORM\Index(name: 'idx_identity_owed_administrator_alert_user_id', columns: ['user_id'])]
#[ORM\Index(name: 'idx_identity_owed_administrator_alert_due', columns: ['next_attempt_at', 'id'])]
final class OwedAdministratorAlert
{
    use Identifiable;

    /** Seconds after a first delivery that reached nobody before the next, doubled for each further one. */
    public const int RETRY_DELAY_SECONDS = 300;

    /** The longest delay between two deliveries of one alert, in seconds. */
    public const int MAX_RETRY_DELAY_SECONDS = 21_600;

    /** Doublings past this one cannot raise the delay above {@see MAX_RETRY_DELAY_SECONDS}, nor overflow it. */
    private const int MAX_DOUBLINGS = 16;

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
     * An alert of `$kind` about `$userId`, owed now and due at once, to the administrators of `$organizationId` or, with
     * none, to those of whichever organizations it turns out to concern.
     */
    public static function owe(AdministratorAlertKind $kind, string $userId, ?string $organizationId = null): self
    {
        return new self($userId, $kind, $organizationId);
    }

    /** Says which organization is owed it, once that is known. */
    public function oweTo(string $organizationId): void
    {
        $this->organizationId = self::organization($organizationId);
    }

    /**
     * Counts a delivery that reached no administrator at `$now`, and puts the next one off by the doubled delay.
     */
    public function recordFailedDelivery(DateTimeImmutable $now): void
    {
        ++$this->attempts;

        $doublings = \min($this->attempts - 1, self::MAX_DOUBLINGS);
        $seconds = \min(self::RETRY_DELAY_SECONDS << $doublings, self::MAX_RETRY_DELAY_SECONDS);

        $this->nextAttemptAt = $now->add(new DateInterval('PT' . $seconds . 'S'));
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

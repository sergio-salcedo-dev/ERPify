<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain\Entity;

use DateInterval;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Erpify\Shared\Kernel\Domain\Aggregate\AggregateRoot;
use Erpify\Shared\Privacy\Domain\PersonSubjectReference;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * An erased subject whose anonymising passes are re-run for one window after their erasure schedules it.
 *
 * The erasure rewrites every row naming the subject that exists when it runs. A request already in flight
 * when it starts — one that loaded the subject before the identity row went — can still commit a row naming
 * them afterwards, and the writers able to do that are an open set rather than a list anyone can close. The
 * re-sweep covers that class by mechanism: whatever names the subject inside the window is rewritten on the
 * next tick that runs, whoever wrote it.
 *
 * **This row holds the subject's real id after their erasure, and that is the price of the mechanism.** No
 * other trace of the id survives — that is the erasure's point — so nothing else could tell the sweep what
 * to look for. A fingerprint instead of the id is refused for the reason `docs/adr/audit-activity-log.md`
 * D4 gives: the id space is enumerable, so a hash is a re-identification oracle. What bounds the cost is the
 * owner that deletes the row when the window closes, and the detective source that reports one it failed to
 * delete.
 *
 * Somebody who left one organization and keeps their account is scheduled the same way, for that organization's rows
 * alone. Then the id is a live person's and this row says which organization they left, for the same window.
 *
 * It deliberately carries no pseudonym. Holding the erasure's pseudonym beside the real id would be the
 * id→pseudonym mapping table D4 vetoes by name, short-lived or not, so every re-sweep mints its own.
 *
 * It records no domain event: an event about this row would append the subject's real id to `event_store`,
 * which is the very table the re-sweep exists to keep clean.
 */
#[ORM\Entity]
#[ORM\Table(name: 'identity_erasure_resweep')]
#[ORM\UniqueConstraint(
    name: 'uniq_identity_erasure_resweep_subject_organization',
    columns: ['subject_id', 'organization_id'],
)]
final class ErasureResweep extends AggregateRoot
{
    /**
     * How long after its scheduling a subject is re-swept, and so how long its real id survives in this row.
     * What that leaves uncovered is recorded in `PRODUCTION_SECURITY_CHECKLIST.md` §7 (ADR D4.2 of
     * `docs/adr/audit-activity-log.md`).
     */
    public const string WINDOW = 'PT1H';

    #[ORM\Column(name: 'subject_id', type: Types::GUID)]
    #[PersonSubjectReference(erasedBy: 'src/Iam/Identity/Application/ResweepErasedSubjects.php')]
    private string $subjectId;

    /**
     * The organization the person left, whose rows alone are swept, or none when their account was erased and every
     * organization's are.
     */
    #[ORM\Column(name: 'organization_id', type: Types::GUID, nullable: true)]
    private ?string $organizationId;

    private function __construct(string $subjectId, ?string $organizationId)
    {
        parent::__construct();

        Uuid::ensure($subjectId);

        if (null !== $organizationId) {
            Uuid::ensure($organizationId);
        }

        $this->id = Uuid::generate();
        $this->subjectId = $subjectId;
        $this->organizationId = $organizationId;
    }

    public static function scheduleFor(string $subjectId): self
    {
        return new self($subjectId, null);
    }

    public static function scheduleForOneWhoLeft(string $subjectId, string $organizationId): self
    {
        return new self($subjectId, $organizationId);
    }

    public function subjectId(): string
    {
        return $this->subjectId;
    }

    public function organizationId(): ?string
    {
        return $this->organizationId;
    }

    /**
     * Whether this row's window has closed at `$now`. Strictly later than one window, so a row scheduled
     * exactly one window ago still gets a tick that does not forget it — to the second, since `created_at`
     * is stored without fractions; a five-minute tick never notices the difference.
     */
    public function windowClosedAt(DateTimeImmutable $now): bool
    {
        return $this->createdAt->add(new DateInterval(self::WINDOW)) < $now;
    }

    /**
     * Whether the row should be gone by now: its last tick is due when the window closes, and one more window is left
     * for a tick that is running or was late.
     */
    public function overdueAt(DateTimeImmutable $now): bool
    {
        return $this->windowClosedAt($now->sub(new DateInterval(self::WINDOW)));
    }
}

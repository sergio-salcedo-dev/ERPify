<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain;

use DateTimeImmutable;

/**
 * A security notice that has reached nobody: since when, after how many attempts, and when an operator last heard.
 * `$id` is the row's, only to mark it as reported.
 */
final readonly class OverdueNotice
{
    /** How long a notice may reach nobody, in seconds, before an operator hears of it. */
    public const int OVERDUE_AFTER_SECONDS = 86_400;

    public function __construct(
        public OverdueNoticeSource $source,
        public string $id,
        public DateTimeImmutable $since,
        public int $attempts,
        private ?DateTimeImmutable $reportedAt,
    ) {
    }

    /**
     * Whether an operator has to hear of it at `$now`: once it is overdue, and again each time it is twice as old as
     * when they last heard. The retries never end, so a line for each of them would never end either; these thin out.
     * A report dated in the future, which a clock set back leaves behind, would silence it for ever, so it counts as
     * none.
     */
    public function isToReportAt(DateTimeImmutable $now): bool
    {
        $due = $this->reportedAt instanceof DateTimeImmutable && $this->reportedAt <= $now
            ? 2 * $this->ageAt($this->reportedAt)
            : self::OVERDUE_AFTER_SECONDS;

        return $this->ageAt($now) >= \max($due, self::OVERDUE_AFTER_SECONDS);
    }

    /** Its age at `$now`, in seconds. */
    public function ageAt(DateTimeImmutable $now): int
    {
        return $now->getTimestamp() - $this->since->getTimestamp();
    }
}

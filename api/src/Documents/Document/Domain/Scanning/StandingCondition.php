<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Domain\Scanning;

use DateTimeImmutable;

/**
 * A condition of the scanner that has been true at every pass since an instant, and when it was last reported. It
 * decides when a report is due: once it has stood long enough not to be a restart, and then at an interval, so a
 * condition that lasts for days writes a bounded number of lines.
 */
final readonly class StandingCondition
{
    public function __construct(
        public DateTimeImmutable $since,
        public ?DateTimeImmutable $reportedAt = null,
    ) {
    }

    public function isDue(DateTimeImmutable $now, int $afterSeconds, int $everySeconds): bool
    {
        return $this->reportedAt instanceof DateTimeImmutable
            ? $now->getTimestamp() - $this->reportedAt->getTimestamp() >= $everySeconds
            : $now->getTimestamp() - $this->since->getTimestamp() >= $afterSeconds;
    }

    public function reported(DateTimeImmutable $now): self
    {
        return new self($this->since, $now);
    }

    public function wasReported(): bool
    {
        return $this->reportedAt instanceof DateTimeImmutable;
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Domain\Scanning;

use DateTimeImmutable;

/**
 * A condition of the scanner that has been true at every pass since an instant, the last pass that saw it, and when it
 * was last reported. It decides when a report is due: once it has stood long enough not to be a restart, and then at an
 * interval, so a condition that lasts for days writes a bounded number of lines.
 */
final readonly class StandingCondition
{
    private function __construct(
        public DateTimeImmutable $since,
        public DateTimeImmutable $seenAt,
        public ?DateTimeImmutable $reportedAt,
    ) {
    }

    public static function begun(DateTimeImmutable $now): self
    {
        return new self($now, $now, null);
    }

    public static function restore(
        DateTimeImmutable $since,
        DateTimeImmutable $seenAt,
        ?DateTimeImmutable $reportedAt,
    ): self {
        return new self($since, $seenAt, $reportedAt);
    }

    /**
     * The condition as a pass that sees it now leaves it. It begins now when nobody watched it for longer than
     * `$watchedEverySeconds`, since nothing says it stood meanwhile, and when an instant of it is still to come, which
     * is what a clock set back or a dump of another machine leaves.
     */
    public function seen(DateTimeImmutable $now, int $watchedEverySeconds): self
    {
        $unwatchedSeconds = $now->getTimestamp() - $this->seenAt->getTimestamp();
        $latest = \max($this->since, $this->seenAt, $this->reportedAt ?? $this->since);

        return $unwatchedSeconds > $watchedEverySeconds || $latest > $now
            ? self::begun($now)
            : new self($this->since, $now, $this->reportedAt);
    }

    public function isDue(DateTimeImmutable $now, int $afterSeconds, int $everySeconds): bool
    {
        return $this->reportedAt instanceof DateTimeImmutable
            ? $now->getTimestamp() - $this->reportedAt->getTimestamp() >= $everySeconds
            : $now->getTimestamp() - $this->since->getTimestamp() >= $afterSeconds;
    }

    public function reported(DateTimeImmutable $now): self
    {
        return new self($this->since, $this->seenAt, $now);
    }

    public function wasReported(): bool
    {
        return $this->reportedAt instanceof DateTimeImmutable;
    }
}

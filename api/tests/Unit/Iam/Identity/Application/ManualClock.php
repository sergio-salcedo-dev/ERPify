<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use DateInterval;
use DateTimeImmutable;
use Erpify\Shared\Clock\Domain\Clock;
use Override;

/**
 * A {@see Clock} a test moves forward by hand — from a mail double's send, typically — so a wall-clock budget can be
 * spent without waiting for it. It never consults the ambient clock: the time spent is what it measures, not the
 * instant an aggregate is stamped with.
 *
 * @internal
 */
final class ManualClock implements Clock
{
    public function __construct(private DateTimeImmutable $now)
    {
    }

    public static function at(string $instant): self
    {
        return new self(new DateTimeImmutable($instant));
    }

    #[Override]
    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    public function advance(string $interval): void
    {
        $this->now = $this->now->add(new DateInterval($interval));
    }
}

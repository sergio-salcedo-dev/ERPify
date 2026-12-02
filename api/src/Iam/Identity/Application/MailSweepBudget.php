<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use DateInterval;
use DateTimeImmutable;
use Erpify\Shared\Clock\Domain\Clock;

/**
 * The wall-clock time one mail sweep of the identity maintenance schedule may spend before it leaves the rest of
 * its candidates to the next tick.
 *
 * The sweeps share one single-replica worker with the audit prune, the erasure re-sweep and every other maintenance
 * tick, which run one message at a time: a sweep sending to a mail host that accepts the connection and then answers
 * nothing would otherwise hold that worker for candidates × recipients × the SMTP timeout. The budget is checked
 * before each candidate, so a sweep overruns it by at most one candidate's sends, and what it did not reach stays
 * owed exactly as it was — the sweeps stamp only what a delivery reported.
 *
 * Read from the application's clock, so a frozen test clock never spends it.
 */
final readonly class MailSweepBudget
{
    /**
     * A minute: the four mail sweeps of a five-minute schedule can spend all of theirs in one tick and still leave
     * the worker to the other schedules for most of it.
     */
    public const string WALL_CLOCK = 'PT60S';

    private function __construct(private Clock $clock, private DateTimeImmutable $deadline)
    {
    }

    public static function startingNow(Clock $clock): self
    {
        return new self($clock, $clock->now()->add(new DateInterval(self::WALL_CLOCK)));
    }

    /** Whether the sweep may start on one more candidate. */
    public function allowsAnother(): bool
    {
        return $this->clock->now() < $this->deadline;
    }
}

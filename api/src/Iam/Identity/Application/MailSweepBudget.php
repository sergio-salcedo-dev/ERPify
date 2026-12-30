<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use DateInterval;
use DateTimeImmutable;
use Erpify\Shared\Clock\Domain\Clock;

/**
 * The wall-clock time one mail sweep of the identity maintenance schedule may spend sending before it leaves the
 * rest of its work to the next tick.
 *
 * The sweeps share one single-replica worker with the audit prune, the erasure re-sweep and every other maintenance
 * tick, which run one message at a time: a sweep sending to a mail host that accepts the connection and then answers
 * nothing would otherwise hold that worker for candidates × recipients × the cost of a send. **The budget is read
 * before each send**, so a sweep overruns it by at most the one send it started before its deadline, and the first
 * send it refuses ends the sweep. What it did not reach stays owed exactly as it was: the sweeps stamp only what a
 * delivery reported.
 *
 * **The bound, stated as what it is.** The three mail sweeps of a tick spend at most 3 × {@see WALL_CLOCK} sending,
 * plus one send's overrun each. A send is an SMTP conversation of several operations — connect, greeting, STARTTLS,
 * the envelope, the data — and `MAILER_SMTP_TIMEOUT` (3 s by default) bounds each operation, not the conversation, so
 * one send against a host that answers every command at the last moment costs its round trips × 3 s. That overrun is
 * the residue of a check placed before a send rather than inside it, and it is per sweep, never per candidate.
 *
 * Read from the application's clock, so a frozen test clock never spends it.
 */
final class MailSweepBudget
{
    /**
     * Fifteen seconds: the three mail sweeps of a five-minute schedule together spend under a minute sending in the
     * worst tick and leave the worker to the other schedules for the rest of it.
     */
    public const string WALL_CLOCK = 'PT15S';

    private bool $refused = false;

    private function __construct(private readonly Clock $clock, private readonly DateTimeImmutable $deadline)
    {
    }

    public static function startingNow(Clock $clock): self
    {
        return new self($clock, $clock->now()->add(new DateInterval(self::WALL_CLOCK)));
    }

    /**
     * A part of what is left, ending `$interval` from now and never later than the whole: for a sweep that has
     * somebody else waiting. A part that refuses a send ends itself and not the sweep.
     */
    public function turnOf(string $interval): self
    {
        return new self($this->clock, \min($this->deadline, $this->clock->now()->add(new DateInterval($interval))));
    }

    /**
     * Whether the sweep may make one more send. Once it has said no it says no for the rest of the sweep, so a sweep
     * never resumes sending after a refusal however its clock reads.
     */
    public function allowsAnotherSend(): bool
    {
        if (!$this->refused && $this->clock->now() >= $this->deadline) {
            $this->refused = true;
        }

        return !$this->refused;
    }

    /** Whether a send was refused: the signal for a sweep to start on no further candidate. */
    public function refusedASend(): bool
    {
        return $this->refused;
    }
}

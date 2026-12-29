<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain;

use DateInterval;
use DateTimeImmutable;

/**
 * How often the administrators of an organization may be alerted about the sign-in lockouts of one person. Anybody who
 * knows an address can trip a lockout every fifteen minutes, so the pace bounds the mail an attacker can cause, and it
 * also bounds how long a cheap lockout can hold back the news of the ones behind it.
 *
 * The first alert goes at once. The one after it waits an hour, and each further one twice the wait before, up to a
 * day. A run is over once {@see QUIET_HOURS} have passed since its last alert, and the next lockout starts a new one.
 * So the lockouts of one person cause at most five alerts in any day in each organization they administer. That bound
 * is per locked person and not per organization: with N administrators all locked, each reported to the other N − 1,
 * an organization gets 5·N·(N − 1) mails in the worst day. A lockout behind a single decoy is held for an hour. Six
 * alerts, which take some 31 hours, bring a run to its longest wait, and one lockout every 47 hours keeps it there.
 */
final class LockoutAlertPace
{
    /** Longer than the longest wait, so a lockout held for the whole of it still belongs to the run that held it. */
    private const int QUIET_HOURS = 48;

    private const int LONGEST_WAIT_HOURS = 24;

    /** The place in a run from which every wait is the longest one. */
    private const int SLOWEST = 6;

    /** Whether `$now` is past the wait that follows the `$run`-th alert of a run, sent at `$alertedAt`. */
    public static function allowsAnotherAt(DateTimeImmutable $now, DateTimeImmutable $alertedAt, int $run): bool
    {
        $hours = \min(1 << \max(0, \min($run, self::SLOWEST) - 1), self::LONGEST_WAIT_HOURS);

        return $now > self::hoursAfter($alertedAt, $hours);
    }

    /** The place in its run of an alert owed at `$now`, after the `$run`-th one sent at `$alertedAt`. */
    public static function next(DateTimeImmutable $now, ?DateTimeImmutable $alertedAt, int $run): int
    {
        return $alertedAt instanceof DateTimeImmutable && $now <= self::hoursAfter($alertedAt, self::QUIET_HOURS)
            ? \min($run + 1, self::SLOWEST)
            : 1;
    }

    private static function hoursAfter(DateTimeImmutable $instant, int $hours): DateTimeImmutable
    {
        return $instant->add(new DateInterval(\sprintf('PT%dH', $hours)));
    }
}

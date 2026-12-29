<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Domain;

use DateInterval;
use DateTimeImmutable;
use Erpify\Iam\Identity\Domain\LockoutAlertPace;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The bound on the mail somebody who can trip lockouts at will can cause, and the longest a lockout is held for it.
 *
 * @internal
 */
#[CoversClass(LockoutAlertPace::class)]
final class LockoutAlertPaceTest extends TestCase
{
    private const string START = '2041-03-07T10:00:00+00:00';

    private const int FOR_EVER = 24 * 20;

    /**
     * Under a lockout every minute, the alerts go at these hours and no others: five in the first day, one a day after.
     */
    #[Test]
    public function anAttackThatNeverStopsIsAlertedAtAWaitThatDoublesUpToADay(): void
    {
        $hours = $this->hoursAlerted(static fn (): bool => true);

        $this->assertSame([0, 1, 3, 7, 15, 31, 55, 79], \array_slice($hours, 0, 8));
    }

    /**
     * An attacker who stops for as long as it takes to start a new run gains nothing in any one day.
     */
    #[Test]
    public function noDayHoldsMoreThanFiveAlertsHoweverTheLockoutsAreSpaced(): void
    {
        foreach ([1, 12, 24, 25, 48, 49, 60] as $pause) {
            $hours = $this->hoursAlerted(static fn (int $hour): bool => $hour % (16 + $pause) <= 16);
            $busiest = \max(\array_map(
                static fn (int $from): int => \count(\array_filter(
                    $hours,
                    static fn (int $hour): bool => $hour >= $from && $hour < $from + 24,
                )),
                $hours,
            ));

            $this->assertLessThanOrEqual(5, $busiest, \sprintf('with a pause of %d hours', $pause));
        }
    }

    #[Test]
    public function aRunIsOverAfterTwoQuietDays(): void
    {
        $alertedAt = new DateTimeImmutable(self::START);
        $end = $alertedAt->add(new DateInterval('P2D'));

        $this->assertSame(1, LockoutAlertPace::next($alertedAt, null, 0));
        $this->assertSame(4, LockoutAlertPace::next($end, $alertedAt, 3));
        $this->assertSame(1, LockoutAlertPace::next($end->add(new DateInterval('PT1S')), $alertedAt, 3));
    }

    /**
     * @param callable(int): bool $attacking whether lockouts trip in an hour
     *
     * @return non-empty-list<int> the hours since the start in which an alert was owed
     */
    private function hoursAlerted(callable $attacking): array
    {
        $start = new DateTimeImmutable(self::START);
        $alertedAt = null;
        $run = 0;
        $hours = [];

        for ($minute = 0; $minute < self::FOR_EVER * 60; ++$minute) {
            $now = $start->add(new DateInterval(\sprintf('PT%dM', $minute)));
            $isDue = !$alertedAt instanceof DateTimeImmutable
                || LockoutAlertPace::allowsAnotherAt($now, $alertedAt, $run);

            if ($isDue && $attacking(\intdiv($minute, 60))) {
                $run = LockoutAlertPace::next($now, $alertedAt, $run);
                $alertedAt = $now;
                $hours[] = \intdiv($minute, 60);
            }
        }

        $this->assertNotSame([], $hours);

        return $hours;
    }
}

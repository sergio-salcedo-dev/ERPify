<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Domain\Entity;

use DateInterval;
use DateTimeImmutable;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\OwedLockouts;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Whether a lockout of this identity is still to be dealt with: counted by the lock that tripped it, alike for
 * everybody, kept through a lift, dealt with once the alert about it is owed and held, not dropped, by the wait after
 * the last. Whether anybody is owed one at all is asked of the memberships, which the identity does not know.
 *
 * @internal
 */
#[CoversClass(User::class)]
final class UserLockoutAlertTest extends TestCase
{
    private const string NOW = '2041-03-07T10:15:20+00:00';

    #[Test]
    public function aLockThatTrippedIsStillToBeDealtWith(): void
    {
        $now = $this->now();

        $this->assertSame(1, $this->lockedAt($now)->lockoutsOwedToAdministrators($now)?->latestOrdinal);
        $this->assertNull(
            UserMother::create()->lockoutsOwedToAdministrators($now),
            'an identity never locked is owed nothing',
        );
    }

    /**
     * The attempts before the tenth stamp nothing: the alert is about the lock, and a run of typos is not one.
     */
    #[Test]
    public function attemptsThatDoNotTripTheLockOweNothing(): void
    {
        $user = UserMother::create();

        for ($attempt = 1; $attempt < User::MAX_FAILED_ATTEMPTS; ++$attempt) {
            $user->recordFailedAttempt($this->now());
        }

        $this->assertNull($user->lockoutsOwedToAdministrators($this->now()));
    }

    #[Test]
    public function aLiftedLockStaysOwedAndTheAlertSettlesIt(): void
    {
        $now = $this->now();
        $user = $this->lockedAt($now);

        $user->clearLockout();
        $this->assertSame(1, $user->lockoutsOwedToAdministrators($now)?->latestOrdinal, 'the lift retired it');

        $user->markLockoutAlertOwed(1, $now);
        $this->assertNull($user->lockoutsOwedToAdministrators($now->add(new DateInterval('P2D'))));
    }

    /**
     * A lockout tripped inside the wait after an alert is not due until the wait is over, and is then due rather than
     * forgotten, with those held beside it; the boundary belongs to the wait.
     */
    #[Test]
    public function lockoutsInsideTheWaitAreHeldAndThenOwedTogether(): void
    {
        $now = $this->now();
        $user = $this->lockedAt($now);
        $user->markLockoutAlertOwed(1, $now);
        $this->lock($user, $now->add(new DateInterval('PT20M')));
        $latest = $now->add(new DateInterval('PT40M'));
        $this->lock($user, $latest);
        $end = $now->add(new DateInterval('PT1H'));

        $this->assertNull($user->lockoutsOwedToAdministrators($end), 'the end of the wait still holds it');

        $owed = $user->lockoutsOwedToAdministrators($end->add(new DateInterval('PT1S')));
        $this->assertOwed(3, 2, $latest, $owed);
    }

    /**
     * Each lockout has an identity of its own, its ordinal, so two lockouts tripped at the same instant
     * — an unlock and ten more failures inside one stored second — are two: the alert that reported the first
     * leaves the second owed. The instant of the latest outlives the lift, which drops the expiry.
     */
    #[Test]
    public function aSecondLockoutAtTheSameInstantStaysOwedAfterTheFirstIsReported(): void
    {
        $now = $this->now();
        $user = $this->lockedAt($now);
        $user->clearLockout();
        $this->lock($user, $now);
        $user->clearLockout();

        $user->markLockoutAlertOwed(1, $now);

        $this->assertOwed(2, 1, $now, $user->lockoutsOwedToAdministrators($now->add(new DateInterval('PT2H'))));
    }

    /**
     * With nobody to tell, the lockout is over and no wait starts: the next one is due at once.
     */
    #[Test]
    public function aDischargedLockoutStartsNoWait(): void
    {
        $now = $this->now();
        $user = $this->lockedAt($now);

        $user->dischargeLockout(1);
        $this->assertNull($user->lockoutsOwedToAdministrators($now->add(new DateInterval('P2D'))));

        $user->clearLockout();
        $this->lock($user, $now);
        $this->assertSame(2, $user->lockoutsOwedToAdministrators($now)?->latestOrdinal);
    }

    /**
     * The aggregate keeps the place in the run, so an attack that lasts is alerted at the hours the pace gives: a
     * lockout every minute, and the wait doubles after each alert up to a day.
     */
    #[Test]
    public function aLastingAttackIsAlertedAtAWaitThatDoubles(): void
    {
        $user = UserMother::create();
        $hours = [];

        for ($minute = 0; $minute < 60 * 60; ++$minute) {
            $now = $this->now()->add(new DateInterval("PT{$minute}M"));
            $user->clearLockout();
            $this->lock($user, $now);
            $owed = $user->lockoutsOwedToAdministrators($now);

            if ($owed instanceof OwedLockouts) {
                $user->markLockoutAlertOwed($owed->latestOrdinal, $now);
                $hours[] = \intdiv($minute, 60);
            }
        }

        $this->assertSame([0, 1, 3, 7, 15, 31, 55], $hours);
    }

    /** A late stamp never rolls the reported lockout back below one an earlier alert already discharged. */
    #[Test]
    public function aStaleReportNeverReopensALockoutAlreadyReported(): void
    {
        $now = $this->now();
        $user = $this->lockedAt($now);
        $user->markLockoutAlertOwed(1, $now);
        $user->markLockoutAlertOwed(0, $now);

        $this->assertNull($user->lockoutsOwedToAdministrators($now->add(new DateInterval('P2D'))));
    }

    private function lockedAt(DateTimeImmutable $now): User
    {
        $user = UserMother::create();
        $this->lock($user, $now);

        return $user;
    }

    private function assertOwed(int $latestOrdinal, int $count, DateTimeImmutable $latestAt, ?OwedLockouts $owed): void
    {
        $this->assertInstanceOf(OwedLockouts::class, $owed, 'the lockout was lost');
        $this->assertSame([$latestOrdinal, $count], [$owed->latestOrdinal, $owed->count]);
        $this->assertSame($latestAt->format('U.u'), $owed->latestAt?->format('U.u'));
    }

    private function lock(User $user, DateTimeImmutable $at): void
    {
        for ($attempt = 0; $attempt < User::MAX_FAILED_ATTEMPTS; ++$attempt) {
            $user->recordFailedAttempt($at);
        }

        $this->assertTrue($user->isLockedAt($at));
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::NOW);
    }
}

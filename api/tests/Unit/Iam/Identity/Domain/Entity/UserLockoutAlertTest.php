<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Domain\Entity;

use DateInterval;
use DateTimeImmutable;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Whether a lockout of this identity is still to be dealt with: counted by the lock that tripped it, alike for
 * everybody, kept through a lift, dealt with once the alert about it is owed and held, not dropped, by the window.
 * Whether anybody is owed one at all is asked of the memberships, which the identity does not know.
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
        $staleFrom = $this->staleFrom($now);

        $this->assertSame(1, $this->lockedAt($now)->lockoutOwedToAdministrators($staleFrom));
        $this->assertNull(
            UserMother::create()->lockoutOwedToAdministrators($staleFrom),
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

        $this->assertNull($user->lockoutOwedToAdministrators($this->staleFrom($this->now())));
    }

    #[Test]
    public function aLiftedLockStaysOwedAndTheAlertSettlesIt(): void
    {
        $now = $this->now();
        $user = $this->lockedAt($now);

        $user->clearLockout();
        $this->assertSame(1, $user->lockoutOwedToAdministrators($this->staleFrom($now)), 'the lift retired it');

        $user->markLockoutAlertOwed(1, $now);
        $this->assertNull($user->lockoutOwedToAdministrators($this->staleFrom($now->add(new DateInterval('P2D')))));
    }

    /**
     * A lockout tripped again inside the window is not due until the window lapses, and is then due rather than
     * forgotten; the boundary belongs to the window, as the owner's notice window's does.
     */
    #[Test]
    public function aLockoutInsideTheWindowIsHeldUntilTheWindowLapses(): void
    {
        $now = $this->now();
        $user = $this->lockedAt($now);
        $user->markLockoutAlertOwed(1, $now);

        $later = $now->add(new DateInterval('PT1H'));
        $this->lock($user, $later);

        $this->assertNull($user->lockoutOwedToAdministrators($now), 'a stamp on the cutoff still suppresses');
        $this->assertNull($user->lockoutOwedToAdministrators($now->sub(new DateInterval('PT1S'))));
        $this->assertSame(2, $user->lockoutOwedToAdministrators($now->add(new DateInterval('PT1S'))));
    }

    /**
     * The alert discharges the lockout it reported, not every lockout up to the instant it was stamped: one tripped
     * after the read — the same second as the stamp included — stays owed.
     */
    #[Test]
    public function anAlertDischargesOnlyTheLockoutItReported(): void
    {
        $now = $this->now();
        $user = $this->lockedAt($now);
        $relockedAt = $now->add(new DateInterval('PT20M'));
        $this->lock($user, $relockedAt);

        $user->markLockoutAlertOwed(1, $relockedAt);

        $this->assertSame(
            2,
            $user->lockoutOwedToAdministrators($relockedAt->add(new DateInterval('PT1S'))),
            'the lockout tripped in the second the alert was stamped was dropped',
        );
    }

    /**
     * Each lockout has an identity of its own, its ordinal, so two lockouts tripped at the same instant
     * — an unlock and ten more failures inside one stored second — are two: the alert that reported the first
     * leaves the second owed.
     */
    #[Test]
    public function aSecondLockoutAtTheSameInstantStaysOwedAfterTheFirstIsReported(): void
    {
        $now = $this->now();
        $user = $this->lockedAt($now);
        $reported = $user->lockoutOwedToAdministrators($this->staleFrom($now));
        $this->assertSame(1, $reported);

        $user->clearLockout();
        $this->lock($user, $now);
        $user->markLockoutAlertOwed($reported, $now);

        $pastTheWindow = $now->add(new DateInterval('PT1S'));
        $this->assertSame(2, $user->lockoutOwedToAdministrators($pastTheWindow), 'the same-second lockout was lost');
    }

    /**
     * With nobody to tell, the lockout is over and no window opens: the next one is due at once.
     */
    #[Test]
    public function aDischargedLockoutOpensNoWindow(): void
    {
        $now = $this->now();
        $user = $this->lockedAt($now);

        $user->dischargeLockout(1);
        $this->assertNull($user->lockoutOwedToAdministrators($now->add(new DateInterval('P2D'))));

        $user->clearLockout();
        $this->lock($user, $now->add(new DateInterval('PT1H')));
        $this->assertSame(2, $user->lockoutOwedToAdministrators($this->staleFrom($now)));
    }

    /** A late stamp never rolls the reported lockout back below one an earlier alert already discharged. */
    #[Test]
    public function aStaleReportNeverReopensALockoutAlreadyReported(): void
    {
        $now = $this->now();
        $user = $this->lockedAt($now);
        $user->markLockoutAlertOwed(1, $now);
        $user->markLockoutAlertOwed(0, $now);

        $this->assertNull($user->lockoutOwedToAdministrators($now->add(new DateInterval('P2D'))));
    }

    private function lockedAt(DateTimeImmutable $now): User
    {
        $user = UserMother::create();
        $this->lock($user, $now);

        return $user;
    }

    private function lock(User $user, DateTimeImmutable $at): void
    {
        for ($attempt = 0; $attempt < User::MAX_FAILED_ATTEMPTS; ++$attempt) {
            $user->recordFailedAttempt($at);
        }

        $this->assertTrue($user->isLockedAt($at));
    }

    private function staleFrom(DateTimeImmutable $now): DateTimeImmutable
    {
        return $now->sub(new DateInterval('P1D'));
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::NOW);
    }
}

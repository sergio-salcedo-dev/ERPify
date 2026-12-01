<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Domain\Entity;

use DateInterval;
use DateTimeImmutable;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Whether the other active administrators are owed an alert about this identity's lockout: owed by a lock that tripped
 * while the identity held `ADMIN`, kept through a lift, discharged by an alert and held, not dropped, by the window.
 *
 * @internal
 */
#[CoversClass(User::class)]
final class UserPrivilegedLockoutAlertTest extends TestCase
{
    private const string NOW = '2041-03-07T10:15:20+00:00';

    #[Test]
    public function onlyALockTrippedWhileHoldingAdminIsOwedTheAlert(): void
    {
        $now = $this->now();
        $staleFrom = $this->staleFrom($now);

        $this->assertSame($now, $this->lockedAt($now, Role::ADMIN)->lockoutOwedToAdministrators($staleFrom));
        $this->assertNull($this->lockedAt($now, Role::MANAGER)->lockoutOwedToAdministrators($staleFrom));
        $this->assertNull(
            UserMother::create(roles: [Role::ADMIN])->lockoutOwedToAdministrators($staleFrom),
            'an administrator never locked is owed nothing',
        );
    }

    /**
     * The attempts before the tenth stamp nothing: the alert is about the lock, and a run of typos is not one.
     */
    #[Test]
    public function attemptsThatDoNotTripTheLockOweNothing(): void
    {
        $user = UserMother::create(roles: [Role::ADMIN]);

        for ($attempt = 1; $attempt < User::MAX_FAILED_ATTEMPTS; ++$attempt) {
            $user->recordFailedAttempt($this->now());
        }

        $this->assertNull($user->lockoutOwedToAdministrators($this->staleFrom($this->now())));
    }

    #[Test]
    public function aLiftedLockStaysOwedAndAnAlertDischargesIt(): void
    {
        $now = $this->now();
        $user = $this->lockedAt($now, Role::ADMIN);

        $user->clearLockout();
        $this->assertSame($now, $user->lockoutOwedToAdministrators($this->staleFrom($now)), 'the lift retired it');

        $user->markAdministratorsAlertedOfLockout($now, $now);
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
        $user = $this->lockedAt($now, Role::ADMIN);
        $user->markAdministratorsAlertedOfLockout($now, $now);

        $later = $now->add(new DateInterval('PT1H'));
        $this->lock($user, $later);

        $this->assertNull($user->lockoutOwedToAdministrators($now), 'a stamp on the cutoff still suppresses');
        $this->assertNull($user->lockoutOwedToAdministrators($now->sub(new DateInterval('PT1S'))));
        $this->assertSame($later, $user->lockoutOwedToAdministrators($now->add(new DateInterval('PT1S'))));
    }

    /**
     * The alert discharges the lockout it reported, not every lockout up to the instant it was stamped: one tripped
     * after the read — the same second as the stamp included — stays owed.
     */
    #[Test]
    public function anAlertDischargesOnlyTheLockoutItReported(): void
    {
        $now = $this->now();
        $user = $this->lockedAt($now, Role::ADMIN);
        $relockedAt = $now->add(new DateInterval('PT20M'));
        $this->lock($user, $relockedAt);

        $user->markAdministratorsAlertedOfLockout($now, $relockedAt);

        $this->assertSame(
            $relockedAt,
            $user->lockoutOwedToAdministrators($relockedAt->add(new DateInterval('PT1S'))),
            'the lockout tripped in the second the alert was stamped was dropped',
        );
    }

    private function lockedAt(DateTimeImmutable $now, Role $role): User
    {
        $user = UserMother::create(roles: [$role]);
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

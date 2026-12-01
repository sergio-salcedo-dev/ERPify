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

        $this->assertTrue($this->lockedAt($now, Role::ADMIN)->owesAdministratorsLockoutAlert($staleFrom));
        $this->assertFalse($this->lockedAt($now, Role::MANAGER)->owesAdministratorsLockoutAlert($staleFrom));
        $this->assertFalse(
            UserMother::create(roles: [Role::ADMIN])->owesAdministratorsLockoutAlert($this->staleFrom($now)),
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

        $this->assertFalse($user->owesAdministratorsLockoutAlert($this->staleFrom($this->now())));
    }

    #[Test]
    public function aLiftedLockStaysOwedAndAnAlertDischargesIt(): void
    {
        $now = $this->now();
        $user = $this->lockedAt($now, Role::ADMIN);

        $user->clearLockout();
        $this->assertTrue($user->owesAdministratorsLockoutAlert($this->staleFrom($now)), 'the lift retired the alert');

        $user->markAdministratorsAlertedOfLockout($now);
        $this->assertFalse($user->owesAdministratorsLockoutAlert($this->staleFrom($now->add(new DateInterval('P2D')))));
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
        $user->markAdministratorsAlertedOfLockout($now);

        $later = $now->add(new DateInterval('PT1H'));
        $this->lock($user, $later);

        $this->assertFalse($user->owesAdministratorsLockoutAlert($now), 'a stamp on the cutoff still suppresses');
        $this->assertFalse($user->owesAdministratorsLockoutAlert($now->sub(new DateInterval('PT1S'))));
        $this->assertTrue($user->owesAdministratorsLockoutAlert($now->add(new DateInterval('PT1S'))));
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

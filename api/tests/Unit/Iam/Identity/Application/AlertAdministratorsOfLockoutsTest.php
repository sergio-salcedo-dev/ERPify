<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use DateTimeImmutable;
use Erpify\Iam\Identity\Application\AlertAdministratorsOfLockouts;
use Erpify\Iam\Identity\Application\SendAccountLockedEmailBestEffort;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The administrators' lockout alert, driven against a directory that filters nothing, so the aggregate decides alone
 * who is owed it: every other active administrator is alerted about an `ADMIN` identity's lockout once per locked
 * identity per day, a lift before the tick does not retire it, a member's lockout alerts nobody, and the window is
 * stamped only behind a send that reached someone.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the sweep's directory, address book, repository, mail and clock
 */
#[CoversClass(AlertAdministratorsOfLockouts::class)]
final class AlertAdministratorsOfLockoutsTest extends TestCase
{
    private const string NOW = '2041-03-07T10:15:20+00:00';

    private const string LOCKED_ID = '0190f500-0000-7000-8000-0000000000a1';

    private const string LOCKED_EMAIL = 'locked-admin@erpify.test';

    private const string FIRST_ADMIN_ID = '0190f500-0000-7000-8000-0000000000a2';

    private const string FIRST_ADMIN = 'first-admin@erpify.test';

    private const string SECOND_ADMIN_ID = '0190f500-0000-7000-8000-0000000000a3';

    private const string SECOND_ADMIN = 'second-admin@erpify.test';

    protected function setUp(): void
    {
        parent::setUp();
        SystemClock::set(FixedClock::at(self::NOW));
    }

    #[Test]
    public function everyOtherActiveAdministratorIsAlertedAndTheLockedOneIsNot(): void
    {
        $repository = $this->repositoryOf($this->lockedAt(self::NOW, Role::ADMIN));
        $emails = new RecordingAccountLockedEmailSender();

        $this->sweep($repository, $emails, self::NOW);

        $this->assertSame([self::FIRST_ADMIN, self::SECOND_ADMIN], $emails->alertedTo);
        $this->assertSame([], $emails->sentTo, 'the owner is told by the owners\' sweep, never here');
        $this->assertCount(1, $repository->saved, 'the window is stamped once');
    }

    /**
     * Once per locked identity per day: a lockout tripped again inside the window is held, not dropped, and the first
     * tick after the window reports it.
     */
    #[Test]
    public function aLockoutInsideTheWindowWaitsForTheWindowAndIsThenAlertedOnce(): void
    {
        $user = $this->lockedAt(self::NOW, Role::ADMIN);
        $repository = $this->repositoryOf($user);
        $emails = new RecordingAccountLockedEmailSender();

        $this->sweep($repository, $emails, self::NOW);
        $this->lock($user, '2041-03-07T12:00:00+00:00');
        $this->sweep($repository, $emails, '2041-03-07T12:05:00+00:00');
        $this->sweep($repository, $emails, '2041-03-08T10:00:00+00:00');

        $this->assertSame([self::FIRST_ADMIN, self::SECOND_ADMIN], $emails->alertedTo, 'nothing inside the window');

        $this->sweep($repository, $emails, '2041-03-08T10:20:00+00:00');
        $this->sweep($repository, $emails, '2041-03-08T10:25:00+00:00');

        $this->assertSame(
            [self::FIRST_ADMIN, self::SECOND_ADMIN, self::FIRST_ADMIN, self::SECOND_ADMIN],
            $emails->alertedTo,
            'the held lockout is alerted once the window lapsed, and only once',
        );
    }

    /**
     * An unlock, a password reset, a redeemed recovery secret or a password change may lift the lock before the tick;
     * the alert is owed by the lockout, not by the lock.
     */
    #[Test]
    public function aLockoutLiftedBeforeTheTickIsStillAlerted(): void
    {
        $user = $this->lockedAt(self::NOW, Role::ADMIN);
        $user->clearLockout();
        $emails = new RecordingAccountLockedEmailSender();

        $this->sweep($this->repositoryOf($user), $emails, self::NOW);

        $this->assertSame([self::FIRST_ADMIN, self::SECOND_ADMIN], $emails->alertedTo);
    }

    #[Test]
    public function aMembersLockoutAlertsNobody(): void
    {
        $repository = $this->repositoryOf($this->lockedAt(self::NOW, Role::MANAGER));
        $emails = new RecordingAccountLockedEmailSender();

        $this->sweep($repository, $emails, self::NOW);

        $this->assertSame([], $emails->alertedTo);
        $this->assertSame([], $repository->saved);
    }

    /**
     * A mailer outage never buys a day of silence: nothing reached anyone, so nothing is stamped and the next tick
     * tries again. One administrator reached is enough to stamp, so one dead mailbox cannot keep the alert owed.
     */
    #[Test]
    public function theWindowIsStampedOnlyBehindASendThatReachedSomeone(): void
    {
        $repository = $this->repositoryOf($this->lockedAt(self::NOW, Role::ADMIN));
        $down = new RecordingAccountLockedEmailSender([self::FIRST_ADMIN, self::SECOND_ADMIN]);

        $this->sweep($repository, $down, self::NOW);

        $this->assertSame([], $down->alertedTo);
        $this->assertSame([], $repository->saved, 'a failed alert stamped the window');

        $halfDown = new RecordingAccountLockedEmailSender([self::FIRST_ADMIN]);
        $this->sweep($repository, $halfDown, '2041-03-07T10:20:20+00:00');
        $this->sweep($repository, $halfDown, '2041-03-07T10:25:20+00:00');

        $this->assertSame([self::SECOND_ADMIN], $halfDown->alertedTo, 'alerted once, then inside the window');
    }

    /**
     * With no other active administrator nobody can be told; the alert is discharged rather than kept for an
     * administrator appointed later, who would otherwise be told of a lockout long over.
     */
    #[Test]
    public function withNoOtherAdministratorTheAlertIsDischarged(): void
    {
        $user = $this->lockedAt(self::NOW, Role::ADMIN);
        $repository = $this->repositoryOf($user);
        $emails = new RecordingAccountLockedEmailSender();

        (new AlertAdministratorsOfLockouts(
            new FixedPrivilegedLockoutDirectory([self::LOCKED_ID]),
            $repository,
            new FixedSecondStepNoticeDirectory([], [self::LOCKED_ID => self::LOCKED_EMAIL]),
            new SendAccountLockedEmailBestEffort($emails, new NullLogger()),
            FixedClock::at(self::NOW),
        ))->alertAdministrators();

        $this->assertSame([], $emails->alertedTo);
        $this->assertFalse($user->owesAdministratorsLockoutAlert(new DateTimeImmutable('2041-03-09T00:00:00+00:00')));
    }

    #[Test]
    public function anIdentityGoneSinceItWasListedIsAlertedNothing(): void
    {
        $repository = new InMemoryUserRepository();
        $emails = new RecordingAccountLockedEmailSender();

        $this->sweep($repository, $emails, self::NOW);

        $this->assertSame([], $emails->alertedTo);
        $this->assertSame([], $repository->saved);
    }

    private function sweep(
        InMemoryUserRepository $repository,
        RecordingAccountLockedEmailSender $emails,
        string $at,
    ): void {
        (new AlertAdministratorsOfLockouts(
            new FixedPrivilegedLockoutDirectory([self::LOCKED_ID]),
            $repository,
            new FixedSecondStepNoticeDirectory([], [
                self::LOCKED_ID => self::LOCKED_EMAIL,
                self::FIRST_ADMIN_ID => self::FIRST_ADMIN,
                self::SECOND_ADMIN_ID => self::SECOND_ADMIN,
            ]),
            new SendAccountLockedEmailBestEffort($emails, new NullLogger()),
            FixedClock::at($at),
        ))->alertAdministrators();
    }

    private function repositoryOf(User $user): InMemoryUserRepository
    {
        $repository = new InMemoryUserRepository();
        $repository->seeded[] = $user;

        return $repository;
    }

    private function lockedAt(string $at, Role $role): User
    {
        $user = UserMother::create(self::LOCKED_ID, self::LOCKED_EMAIL, roles: [$role]);
        $this->lock($user, $at);

        return $user;
    }

    private function lock(User $user, string $at): void
    {
        $now = new DateTimeImmutable($at);

        for ($attempt = 0; $attempt < User::MAX_FAILED_ATTEMPTS; ++$attempt) {
            $user->recordFailedAttempt($now);
        }

        $this->assertTrue($user->isLockedAt($now));
        $user->pullDomainEvents();
    }
}

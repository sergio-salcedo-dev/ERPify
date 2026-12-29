<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Closure;
use DateTimeImmutable;
use Erpify\Iam\Identity\Application\AlertAdministratorsOfLockouts;
use Erpify\Iam\Identity\Application\RecordLockoutNoticeAuditBestEffort;
use Erpify\Iam\Identity\Application\SendAccountLockedEmailBestEffort;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Organization\Membership\Application\FindUserOrganizationId;
use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Audit\Domain\AuditResource;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Double\Tenancy\RecordingOrganizationScope;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Organization\Membership\Application\InMemoryMembershipRepository;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * The administrators' lockout alert, driven against a directory that filters nothing, so the aggregate decides alone
 * who is owed it: every other active administrator is alerted about an `ADMIN` identity's lockout once per locked
 * identity per day, a lift or a demotion before the tick does not retire it, a member's lockout alerts nobody, the
 * window is stamped only behind a send that reached someone, a lockout tripped while the alert is in flight stays
 * owed, a delivered alert is recorded on the trail, every send is within the sweep's budget, and a candidate that
 * keeps failing does not starve the others.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one test per outcome of the sweep
 * @SuppressWarnings("PHPMD.ExcessiveClassLength") the budget and the rotation need the same seeded lockouts and the
 *                                                 same assembly as the window, so they live beside it
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the sweep's directory, address book, repository, mail, audit and
 *                                                   clock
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

    private const int SEED = 20_261_202;

    private RecordingAuditLogger $audit;

    private InMemoryMembershipRepository $memberships;

    private RecordingOrganizationScope $scope;

    protected function setUp(): void
    {
        parent::setUp();
        SystemClock::set(FixedClock::at(self::NOW));
        $this->audit = new RecordingAuditLogger();
        $this->scope = new RecordingOrganizationScope();
        $this->memberships = new InMemoryMembershipRepository();

        foreach ([self::LOCKED_ID, self::FIRST_ADMIN_ID, self::SECOND_ADMIN_ID] as $userId) {
            $this->memberships->save(Membership::grant(Uuid::generate(), $userId, FixedTenantContext::ORGANIZATION_ID));
        }
    }

    #[Test]
    public function everyOtherActiveAdministratorIsAlertedAndTheDeliveryRecorded(): void
    {
        $repository = $this->repositoryOf($this->lockedAt(self::NOW, Role::ADMIN));
        $emails = new RecordingAccountLockedEmailSender();

        $this->sweep($repository, $emails, self::NOW);

        $this->assertSame([self::FIRST_ADMIN, self::SECOND_ADMIN], $emails->alertedTo);
        $this->assertSame([], $emails->sentTo, "the owner is told by the owners' sweep, never here");
        $this->assertCount(1, $repository->saved, 'the window is stamped once');
        $this->assertSame([FixedTenantContext::ORGANIZATION_ID], $this->scope->entered);
        $this->assertSame(['ACCOUNT_LOCKOUT_ADMINISTRATORS_ALERTED'], \array_column($this->audit->records, 'action'));
        $this->assertSame([[]], \array_column($this->audit->records, 'metadata'), 'who was told is not recorded');
        $this->assertSame(
            [self::LOCKED_ID],
            \array_map(
                static fn (?AuditResource $resource): ?string => $resource?->id,
                \array_column($this->audit->records, 'resource'),
            ),
        );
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
     * The alert discharges the lockout it read, never one tripped while it was in flight — even in the same second as
     * the stamp: that one is held for the next window rather than dropped.
     */
    #[Test]
    public function aLockoutTrippedWhileTheAlertIsInFlightStaysOwed(): void
    {
        $user = $this->lockedAt(self::NOW, Role::ADMIN);
        $repository = $this->repositoryOf($user);
        $relockedAt = '2041-03-07T10:45:20+00:00';
        $emails = new RecordingAccountLockedEmailSender(sample: function () use ($user, $relockedAt): bool {
            $this->lock($user, $relockedAt);

            return true;
        });

        $this->sweep($repository, $emails, $relockedAt);

        $this->assertSame(
            2,
            $user->lockoutOwedToAdministrators(new DateTimeImmutable('2041-03-08T11:00:00+00:00')),
            'the lockout tripped during the send is still owed once the window lapses',
        );
    }

    /**
     * Past its wall-clock budget the sweep makes no further send, and the first send it refuses ends the tick: the
     * candidate it did not reach is neither sent to nor stamped, and the next tick finds it owed.
     */
    #[Test]
    public function pastItsBudgetTheSweepLeavesTheRestOwedForTheNextTick(): void
    {
        $repository = $this->repositoryOf($this->lockedAt(self::NOW, Role::ADMIN));

        $others = [self::FIRST_ADMIN_ID => self::FIRST_ADMIN, self::SECOND_ADMIN_ID => self::SECOND_ADMIN];

        foreach ($others as $id => $email) {
            $administrator = UserMother::create($id, $email, roles: [Role::ADMIN]);
            $this->lock($administrator, self::NOW);
            $repository->seeded[] = $administrator;
        }

        $owed = [self::LOCKED_ID, self::FIRST_ADMIN_ID, self::SECOND_ADMIN_ID];
        [$served, $refused, $neverRead] = $this->inServedOrder($owed);
        $clock = ManualClock::at(self::NOW);
        $emails = new RecordingAccountLockedEmailSender(sample: $this->spending($clock, 'PT8S'));

        $this->sweepOf($owed, $repository, $emails, $clock);

        $this->assertCount(2, $emails->alertedTo, 'only the first candidate, to both its recipients');
        $read = \array_values(\array_unique($repository->findByIdCalls));
        $this->assertSame([$served, $refused], $read, 'the first refusal ended the tick');
        $this->assertNotContains($neverRead, $repository->findByIdCalls);
        $this->assertNull($this->owedOf($repository, $served));
        $this->assertSame(1, $this->owedOf($repository, $refused));
        $this->assertSame(1, $this->owedOf($repository, $neverRead));
    }

    /**
     * The budget is read before every send: one that runs out between two recipients stops there, and the lockout is
     * discharged because one administrator was reached — one row, one outcome.
     */
    #[Test]
    public function aBudgetSpentMidCandidateAfterReachingSomeoneStampsAndRecordsIt(): void
    {
        $user = $this->lockedAt(self::NOW, Role::ADMIN);
        $clock = ManualClock::at(self::NOW);
        $emails = new RecordingAccountLockedEmailSender(sample: $this->spending($clock, 'PT16S'));

        $this->sweepOf([self::LOCKED_ID], $this->repositoryOf($user), $emails, $clock);

        $this->assertSame([self::FIRST_ADMIN], $emails->alertedTo, 'the second recipient was past budget');
        $this->assertNull($user->lockoutOwedToAdministrators(new DateTimeImmutable(self::NOW)));
        $this->assertSame(['ACCOUNT_LOCKOUT_ADMINISTRATORS_ALERTED'], \array_column($this->audit->records, 'action'));
    }

    /**
     * A candidate whose budget ran out after sends that all failed reached nobody, so nothing is stamped or recorded
     * and the next tick tries it again.
     */
    #[Test]
    public function aBudgetSpentMidCandidateWithNobodyReachedLeavesItOwed(): void
    {
        $user = $this->lockedAt(self::NOW, Role::ADMIN);
        $repository = $this->repositoryOf($user);
        $clock = ManualClock::at(self::NOW);
        $emails = new RecordingAccountLockedEmailSender([self::FIRST_ADMIN], $this->spending($clock, 'PT16S'));

        $this->sweepOf([self::LOCKED_ID], $repository, $emails, $clock);

        $this->assertCount(1, $emails->samples, 'the second recipient was past budget');
        $this->assertSame([], $repository->saved);
        $this->assertSame(1, $user->lockoutOwedToAdministrators(new DateTimeImmutable(self::NOW)));
        $this->assertSame([], $this->audit->records);
    }

    /**
     * Nothing here backs off a candidate that keeps failing, so the candidates are served in a fresh random order
     * each tick: one whose recipient never answers can spend a tick's budget, never every tick's, and the candidate
     * behind it is reached.
     */
    #[Test]
    public function aCandidateWhoseSendsAlwaysFailDoesNotStarveTheOthersAcrossTicks(): void
    {
        // The second identity's alert goes to the first and to the third administrator; the first's goes to the
        // second, whose mailbox hangs for the whole budget and then refuses.
        $first = $this->lockedAt(self::NOW, Role::ADMIN);
        $second = UserMother::create(self::FIRST_ADMIN_ID, self::FIRST_ADMIN, roles: [Role::ADMIN]);
        $this->lock($second, self::NOW);
        $repository = $this->repositoryOf($first);
        $repository->seeded[] = $second;
        $clock = ManualClock::at(self::NOW);
        $emails = new RecordingAccountLockedEmailSender(
            [self::FIRST_ADMIN],
            static function (string $recipient) use ($clock): void {
                if (self::FIRST_ADMIN === $recipient) {
                    $clock->advance('PT16S');
                }
            },
        );
        $sweep = $this->sweepWith(
            [self::LOCKED_ID, self::FIRST_ADMIN_ID],
            $repository,
            $emails,
            $clock,
            $this->randomizer(),
        );

        for ($tick = 0; $tick < 4; ++$tick) {
            $sweep->alertAdministrators();
        }

        $this->assertNull(
            $second->lockoutOwedToAdministrators(new DateTimeImmutable(self::NOW)),
            'the candidate behind the hanging one was never served',
        );
        $this->assertSame(1, $first->lockoutOwedToAdministrators(new DateTimeImmutable(self::NOW)));
    }

    /**
     * An unlock, a password reset, a redeemed recovery secret or a password change may lift the lock before the tick,
     * and a re-proven administrator may demote or suspend the identity: the alert is owed by the lockout tripped while
     * it held `ADMIN`, not by the lock or the role at the tick.
     */
    #[Test]
    public function aLockoutLiftedOrAnIdentityDemotedBeforeTheTickIsStillAlerted(): void
    {
        $lifted = $this->lockedAt(self::NOW, Role::ADMIN);
        $lifted->clearLockout();

        $demoted = $this->lockedAt(self::NOW, Role::ADMIN);
        $demoted->changeRoles(Role::VIEWER);
        $demoted->suspend();

        foreach ([$lifted, $demoted] as $user) {
            $emails = new RecordingAccountLockedEmailSender();

            $this->sweep($this->repositoryOf($user), $emails, self::NOW);

            $this->assertSame([self::FIRST_ADMIN, self::SECOND_ADMIN], $emails->alertedTo);
        }
    }

    #[Test]
    public function aMembersLockoutAlertsNobody(): void
    {
        $repository = $this->repositoryOf($this->lockedAt(self::NOW, Role::MANAGER));
        $emails = new RecordingAccountLockedEmailSender();

        $this->sweep($repository, $emails, self::NOW);

        $this->assertSame([], $emails->alertedTo);
        $this->assertSame([], $repository->saved);
        $this->assertSame([], $this->audit->records);
    }

    /**
     * A mailer outage never buys a day of silence: nothing reached anyone, so nothing is stamped or recorded and the
     * next tick tries again. One administrator reached is enough to stamp, so one dead mailbox cannot keep the alert
     * owed.
     */
    #[Test]
    public function theWindowIsStampedOnlyBehindASendThatReachedSomeone(): void
    {
        $repository = $this->repositoryOf($this->lockedAt(self::NOW, Role::ADMIN));
        $down = new RecordingAccountLockedEmailSender([self::FIRST_ADMIN, self::SECOND_ADMIN]);

        $this->sweep($repository, $down, self::NOW);

        $this->assertSame([], $down->alertedTo);
        $this->assertSame([], $repository->saved, 'a failed alert stamped the window');
        $this->assertSame([], $this->audit->records, 'a failed alert was recorded as delivered');

        $halfDown = new RecordingAccountLockedEmailSender([self::FIRST_ADMIN]);
        $this->sweep($repository, $halfDown, '2041-03-07T10:20:20+00:00');
        $this->sweep($repository, $halfDown, '2041-03-07T10:25:20+00:00');

        $this->assertSame([self::SECOND_ADMIN], $halfDown->alertedTo, 'alerted once, then inside the window');
    }

    /**
     * With no other active administrator nobody can be told; the alert is discharged — stamped, recorded as nothing —
     * rather than kept for an administrator appointed later, who would otherwise be told of a lockout long over.
     */
    #[Test]
    public function withNoOtherAdministratorTheAlertIsDischarged(): void
    {
        $user = $this->lockedAt(self::NOW, Role::ADMIN);
        $repository = $this->repositoryOf($user);
        $emails = new RecordingAccountLockedEmailSender();

        $this->sweep($repository, $emails, self::NOW, [self::LOCKED_ID => self::LOCKED_EMAIL]);

        $this->assertSame([], $emails->alertedTo);
        $this->assertSame([$user], $repository->saved, 'the discharge was not saved');
        $this->assertSame([], $this->audit->records);
        $this->assertNull($user->lockoutOwedToAdministrators(new DateTimeImmutable('2041-03-09T00:00:00+00:00')));
    }

    /**
     * Whose administrators to tell is read from the person's membership. With none there is nobody, and the lockout is
     * discharged rather than offered to another organization's or retried for ever.
     */
    #[Test]
    public function aLockoutOfSomebodyWhoBelongsToNoOrganizationAlertsNobodyAndIsDischarged(): void
    {
        $this->memberships->deleteAllForUser(self::LOCKED_ID);
        $user = $this->lockedAt(self::NOW, Role::ADMIN);
        $repository = $this->repositoryOf($user);
        $emails = new RecordingAccountLockedEmailSender();

        $this->sweep($repository, $emails, self::NOW);

        $this->assertSame([], $emails->alertedTo);
        $this->assertSame([], $this->scope->entered);
        $this->assertSame([$user], $repository->saved, 'the discharge was not saved');
        $this->assertSame([], $this->audit->records);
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

    /**
     * @param array<string, string>|null $administrators id => address; the locked identity and two others by default
     */
    private function sweep(
        InMemoryUserRepository $repository,
        RecordingAccountLockedEmailSender $emails,
        string $at,
        ?array $administrators = null,
    ): void {
        // The subject reads the injected clock and the aggregates the ambient one: both stand at the tick.
        SystemClock::set(FixedClock::at($at));

        $this->sweepWith(
            [self::LOCKED_ID],
            $repository,
            $emails,
            FixedClock::at($at),
            $this->randomizer(),
            $administrators,
        )->alertAdministrators();
    }

    /**
     * @param list<string> $owed the ids the directory hands over
     */
    private function sweepOf(
        array $owed,
        InMemoryUserRepository $repository,
        RecordingAccountLockedEmailSender $emails,
        ManualClock $clock,
    ): void {
        $this->sweepWith($owed, $repository, $emails, $clock, $this->randomizer())->alertAdministrators();
    }

    /**
     * @param list<string>               $owed           the ids the directory hands over
     * @param array<string, string>|null $administrators id => address; the locked identity and two others by default
     */
    private function sweepWith(
        array $owed,
        InMemoryUserRepository $repository,
        RecordingAccountLockedEmailSender $emails,
        Clock $clock,
        Randomizer $randomizer,
        ?array $administrators = null,
    ): AlertAdministratorsOfLockouts {
        return new AlertAdministratorsOfLockouts(
            new FixedPrivilegedLockoutDirectory($owed),
            $repository,
            new FixedSecondStepNoticeDirectory([], $administrators ?? [
                self::LOCKED_ID => self::LOCKED_EMAIL,
                self::FIRST_ADMIN_ID => self::FIRST_ADMIN,
                self::SECOND_ADMIN_ID => self::SECOND_ADMIN,
            ]),
            new FindUserOrganizationId($this->memberships),
            $this->scope,
            new SendAccountLockedEmailBestEffort($emails, new NullLogger()),
            new RecordLockoutNoticeAuditBestEffort(
                new InMemoryIdentityRowLock($repository),
                IdentityAudits::to($this->audit),
                new NullLogger(),
            ),
            $clock,
            $randomizer,
        );
    }

    /**
     * The order a fresh sweep serves three candidates in.
     *
     * @param list<string> $ids
     *
     * @return array{string, string, string}
     */
    private function inServedOrder(array $ids): array
    {
        $order = $this->randomizer()->shuffleArray($ids);

        return [
            $order[0] ?? $this->fail('three candidates were expected'),
            $order[1] ?? $this->fail('three candidates were expected'),
            $order[2] ?? $this->fail('three candidates were expected'),
        ];
    }

    /**
     * A seeded engine, so a test knows the order a fresh sweep serves its candidates in: a twin built from the same
     * seed shuffles the same list the same way.
     */
    private function randomizer(): Randomizer
    {
        return new Randomizer(new Mt19937(self::SEED));
    }

    /** @return Closure(string): bool advancing `$clock` by `$interval` on each send attempt */
    private function spending(ManualClock $clock, string $interval): Closure
    {
        return static function () use ($clock, $interval): bool {
            $clock->advance($interval);

            return true;
        };
    }

    private function owedOf(InMemoryUserRepository $repository, string $id): ?int
    {
        $user = $repository->findById($id);
        $this->assertInstanceOf(User::class, $user);

        return $user->lockoutOwedToAdministrators(new DateTimeImmutable(self::NOW));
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

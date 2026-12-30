<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use DateInterval;
use DateTimeImmutable;
use Erpify\Iam\Identity\Application\NotifyLockedIdentities;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

/**
 * The sweep, driven against a directory that filters nothing. The aggregate's predicate is therefore the only
 * thing between a seeded identity and a mail here, which is what makes these assertions about the control
 * rather than about a fake reimplementation of its `WHERE` clause.
 *
 * The suppression window itself is falsified at the aggregate, in
 * {@see \Erpify\Tests\Unit\Iam\Identity\Domain\Entity\UserLockoutNoticeTest}. What this file adds is the
 * part no aggregate test can see — that one tick reads the clock once, that the stamp follows a send rather
 * than reserving it, and that a fault on one row does not consume the rest.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the sweep's people, mail, clock and audit
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one test per property of the sweep
 * @SuppressWarnings("PHPMD.ExcessiveClassLength") the same tests
 */
#[CoversClass(NotifyLockedIdentities::class)]
final class NotifyLockedIdentitiesTest extends TestCase
{
    use BuildsLockoutNotifier;

    private const string NOW = '2026-08-11T12:00:00+00:00';

    private const string FIRST_ID = '0190a1b2-c3d4-7e5f-8a9b-000000000001';

    private const string SECOND_ID = '0190a1b2-c3d4-7e5f-8a9b-000000000002';

    private const string THIRD_ID = '0190a1b2-c3d4-7e5f-8a9b-000000000003';

    protected function setUp(): void
    {
        parent::setUp();
        SystemClock::set(FixedClock::at(self::NOW));
    }

    #[Test]
    public function notifiesTheOwnerOfEveryLockedIdentityAndStampsTheWindow(): void
    {
        $now = new DateTimeImmutable(self::NOW);
        $repository = $this->repositoryOf(
            $this->lockedAt($now, self::FIRST_ID),
            $this->lockedAt($now, self::SECOND_ID),
        );
        $sender = new RecordingAccountLockedEmailSender();

        $this->sweep($repository, $sender, new FixedClock($now), self::FIRST_ID, self::SECOND_ID);

        $served = $this->served([self::FIRST_ID, self::SECOND_ID]);
        $this->assertSame($this->emailsOf(...$served), $sender->sentTo);
        $this->assertSame($served, \array_column($sender->recipients, 'userId'));
        $this->assertCount(2, $repository->saved);
    }

    /**
     * The suppression, end to end. Nothing else in the suite pins it: the aggregate proves the predicate
     * answers `false` inside the window, and only a second tick proves the sweep actually asks it before
     * sending rather than mailing on the strength of the candidate query alone.
     */
    #[Test]
    public function aSecondTickInsideTheWindowSendsNothing(): void
    {
        $now = new DateTimeImmutable(self::NOW);
        $repository = $this->repositoryOf($this->lockedAt($now, self::FIRST_ID));
        $sender = new RecordingAccountLockedEmailSender();
        $notifier = $this->notifier($repository, $sender, new FixedClock($now), self::FIRST_ID);

        $notifier->notifyLockedOwners();
        $notifier->notifyLockedOwners();

        $this->assertSame($this->emailsOf(self::FIRST_ID), $sender->sentTo, 'The window must survive the tick.');
    }

    #[Test]
    public function aFailedSendLeavesTheWindowUnspentAndTheSweepFinishesTheRest(): void
    {
        $now = new DateTimeImmutable(self::NOW);
        $repository = $this->repositoryOf(
            $this->lockedAt($now, self::FIRST_ID),
            $this->lockedAt($now, self::SECOND_ID),
            $this->lockedAt($now, self::THIRD_ID),
        );
        [$first, $second, $third] = $this->allServed();
        $sender = new RecordingAccountLockedEmailSender([$this->emailFor($second)]);

        $this->sweep(
            $repository,
            $sender,
            new FixedClock($now),
            self::FIRST_ID,
            self::SECOND_ID,
            self::THIRD_ID,
        );

        $this->assertSame($this->emailsOf($first, $second, $third), $sender->attempted);
        $this->assertSame($this->emailsOf($first, $third), $sender->sentTo);
        $this->assertSame([$first, $second, $third], $this->idsOf($repository->saved), 'the failure is kept too');

        $retry = new FixedClock($now->add(new DateInterval('PT5M')));
        SystemClock::set($retry);
        $sender = new RecordingAccountLockedEmailSender();
        $this->sweep($repository, $sender, $retry, self::FIRST_ID, self::SECOND_ID, self::THIRD_ID);

        $this->assertSame($this->emailsOf($second), $sender->sentTo, 'A send that failed must not consume the day.');
    }

    /**
     * A persistence fault ends the tick instead of being logged over, and the distinction is not cosmetic:
     * Doctrine closes the EntityManager on a failed commit, so a `catch` here would let the sweep walk a dead
     * unit of work and emit one "the sweep continues" warning per remaining identity while continuing nothing.
     *
     * A double cannot show that — {@see InMemoryUserRepository} stays perfectly usable after it throws — so
     * this asserts the property that survives the difference: the throw leaves the use case, and no identity
     * ordered after the fault was stamped. The rows before it keep their notices, and the ones after keep
     * their unspent windows for the next tick.
     */
    #[Test]
    public function aPersistenceFaultEndsTheTickRatherThanBeingLoggedOver(): void
    {
        $now = new DateTimeImmutable(self::NOW);
        $repository = $this->repositoryOf(
            $this->lockedAt($now, self::FIRST_ID),
            $this->lockedAt($now, self::SECOND_ID),
            $this->lockedAt($now, self::THIRD_ID),
        );
        [$first, $second] = $this->allServed();
        $repository->onSave = static function (User $user) use ($second): void {
            if ($second === $user->getId()) {
                throw new RuntimeException('the flush failed');
            }
        };
        $sender = new RecordingAccountLockedEmailSender();

        try {
            $this->sweep(
                $repository,
                $sender,
                new FixedClock($now),
                self::FIRST_ID,
                self::SECOND_ID,
                self::THIRD_ID,
            );
            $this->fail('A persistence fault must leave the sweep so the scheduler logs it at critical.');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame('the flush failed', $runtimeException->getMessage());
        }

        $this->assertSame([$first], $this->idsOf($repository->saved));
        $this->assertSame($this->emailsOf($first, $second), $sender->sentTo);
    }

    /**
     * One `now` for the execution, asserted rather than merely implemented. A {@see FixedClock} cannot see
     * this: it answers the same instant however often it is read, so a per-row read produces identical output.
     * Here every read is a second later than the one before, and the sweep's wall-clock budget reads the clock
     * too, so what is pinned is the instant itself: every stamp carries the first one.
     */
    #[Test]
    public function readsTheClockOnceForTheWholeSweep(): void
    {
        $clock = AdvancingClock::at(self::NOW);
        $now = $clock->firstInstant();
        $repository = $this->repositoryOf(
            $this->lockedAt($now, self::FIRST_ID),
            $this->lockedAt($now, self::SECOND_ID),
            $this->lockedAt($now, self::THIRD_ID),
        );
        $directory = new FixedUntoldLockoutDirectory([self::FIRST_ID, self::SECOND_ID, self::THIRD_ID]);

        $this->notifierWith($repository, new RecordingAccountLockedEmailSender(), $clock, $directory)
            ->notifyLockedOwners()
        ;

        $this->assertCount(3, $repository->saved);
        $this->assertAllStampedAt($now, $repository);
    }

    /**
     * Past its wall-clock budget the sweep makes no further send: the first one it refuses ends the tick, and the
     * owners it did not reach are neither mailed nor stamped, so the next tick finds them owed.
     */
    #[Test]
    public function pastItsBudgetTheSweepStopsAtTheFirstSendItRefusesAndLeavesTheRestOwed(): void
    {
        $now = new DateTimeImmutable(self::NOW);
        $repository = $this->repositoryOf(
            $this->lockedAt($now, self::FIRST_ID),
            $this->lockedAt($now, self::SECOND_ID),
            $this->lockedAt($now, self::THIRD_ID),
        );
        $clock = ManualClock::at(self::NOW);
        $sender = new RecordingAccountLockedEmailSender(sample: static function () use ($clock): bool {
            $clock->advance('PT16S');

            return true;
        });

        $this->sweep($repository, $sender, $clock, self::FIRST_ID, self::SECOND_ID, self::THIRD_ID);

        [$first, $second] = $this->allServed();
        $this->assertSame($this->emailsOf($first), $sender->attempted, 'one send, then the budget was spent');
        $this->assertSame([$first], $this->idsOf($repository->saved));
        $this->assertSame(
            [$first, $second],
            \array_values(\array_unique($repository->findByIdCalls)),
            'the first refusal ended the tick',
        );
    }

    /**
     * A mail server down for longer than the lock lasts delays the notice and never loses it. It is told in the past
     * tense, once, and the notice of a live lock would not be true of it.
     */
    #[Test]
    public function aLockThatLapsedBeforeAnySendIsStillToldInThePastTense(): void
    {
        $now = new DateTimeImmutable(self::NOW);
        $repository = $this->repositoryOf($this->lockedAt($now, self::FIRST_ID));
        $later = $now->add(new DateInterval('PT3H'));
        SystemClock::set(new FixedClock($later));
        $sender = new RecordingAccountLockedEmailSender();

        $this->sweep($repository, $sender, new FixedClock($later), self::FIRST_ID);
        $this->sweep($repository, $sender, new FixedClock($later), self::FIRST_ID);

        $this->assertSame([], $sender->sentTo, 'the notice of a lock in force was sent about one that is over');
        $this->assertSame($this->emailsOf(self::FIRST_ID), $sender->toldOfPastLock);
        $this->assertSame([$now->format('Y-m-d H:i')], $sender->pastLocks, 'it says when the lock was');
    }

    /** The instant of a lock lifted before anybody kept it is not known, and the notice claims none in its place. */
    #[Test]
    public function aPastLockOfUnknownInstantIsToldWithoutOne(): void
    {
        $now = new DateTimeImmutable(self::NOW);
        $user = $this->lockedAt($now, self::FIRST_ID);
        $user->clearLockout();
        (new ReflectionProperty(User::class, 'lastLockoutAt'))->setValue($user, null);
        $sender = new RecordingAccountLockedEmailSender();

        $this->sweep($this->repositoryOf($user), $sender, new FixedClock($now), self::FIRST_ID);

        $this->assertSame([null], $sender->pastLocks);
    }

    /**
     * A notice in the past tense is owed like any other: refused, it is not tried on every tick, and it goes at the
     * first tick after its wait.
     */
    #[Test]
    public function aRefusedNoticeOfAPastLockStaysOwedAndGoesAtTheNextDueTick(): void
    {
        $trippedAt = new DateTimeImmutable(self::NOW);
        $now = $trippedAt->add(new DateInterval('PT3H'));
        SystemClock::set(new FixedClock($now));
        $repository = $this->repositoryOf($this->lockedAt($trippedAt, self::FIRST_ID));
        $refused = new RecordingAccountLockedEmailSender($this->emailsOf(self::FIRST_ID));

        $this->sweep($repository, $refused, new FixedClock($now), self::FIRST_ID);
        $early = new FixedClock($now->add(new DateInterval('PT4M')));
        SystemClock::set($early);
        $this->sweep($repository, $refused, $early, self::FIRST_ID);

        $this->assertCount(1, $refused->attempted, 'tried again before its wait was over');

        $due = new FixedClock($now->add(new DateInterval('PT5M')));
        SystemClock::set($due);
        $sender = new RecordingAccountLockedEmailSender();
        $this->sweep($repository, $sender, $due, self::FIRST_ID);

        $this->assertSame($this->emailsOf(self::FIRST_ID), $sender->toldOfPastLock);
        $this->assertSame([$trippedAt->format('Y-m-d H:i')], $sender->pastLocks);
    }

    /**
     * What the send comes to is written onto the row as it is afterwards, never onto the one read before it: here a
     * second lockout trips while the notice of the first is in flight, and it stays owed.
     */
    #[Test]
    public function theOutcomeIsWrittenOnTheRowReadAgainUnderItsLock(): void
    {
        $now = new DateTimeImmutable(self::NOW);
        $repository = $this->repositoryOf($this->lockedAt($now, self::FIRST_ID));
        $current = $this->lockedAt($now, self::FIRST_ID);
        $current->clearLockout();

        for ($attempt = 0; $attempt < User::MAX_FAILED_ATTEMPTS; ++$attempt) {
            $current->recordFailedAttempt($now);
        }

        $sender = new RecordingAccountLockedEmailSender(sample: static function () use ($repository, $current): void {
            $repository->seeded = [$current];
        });

        $this->sweep($repository, $sender, new FixedClock($now), self::FIRST_ID);

        $this->assertSame([self::FIRST_ID], $repository->forUpdateCalls);
        $this->assertSame([$current], $repository->saved);
        $this->assertSame(2, $current->lockoutOwedToOwner($now, $now->add(new DateInterval('PT1S'))));
    }

    /**
     * In a fixed order a mailbox that hangs would be first on every tick it is due.
     */
    #[Test]
    public function theOwnersAreServedInTheOrderOfTheTickAndNotTheDirectorys(): void
    {
        $ids = [self::FIRST_ID, self::SECOND_ID, self::THIRD_ID];
        $served = $this->served($ids);
        $this->assertNotSame($ids, $served, 'the seed leaves the list as it was, so this proves nothing');
        $now = new DateTimeImmutable(self::NOW);
        $sender = new RecordingAccountLockedEmailSender();

        $this->sweep(
            $this->repositoryOf(...\array_map(fn (string $id): User => $this->lockedAt($now, $id), $ids)),
            $sender,
            new FixedClock($now),
            ...$ids,
        );

        $this->assertSame($this->emailsOf(...$served), $sender->attempted);
    }

    /**
     * Every row is stamped with the instant of the tick. Asserted through the
     * aggregate's own predicate rather than a getter the production code has no use for: a stamp is strictly
     * older than the cutoff or it is not, so bracketing the cutoff on either side of an instant pins the
     * stamp to exactly that instant.
     */
    #[Test]
    public function stampsEveryRowWithTheInstantItQueriedWith(): void
    {
        $now = new DateTimeImmutable(self::NOW);
        $repository = $this->repositoryOf(
            $this->lockedAt($now, self::FIRST_ID),
            $this->lockedAt($now, self::SECOND_ID),
        );

        $this->sweep(
            $repository,
            new RecordingAccountLockedEmailSender(),
            new FixedClock($now),
            self::FIRST_ID,
            self::SECOND_ID,
        );

        $this->assertCount(2, $repository->saved);
        $this->assertAllStampedAt($now, $repository);
    }

    /**
     * The stamp follows a send that reported success. Reserving the window first would turn a mailer outage
     * into a full day of silence about a live lockout, and no assertion taken once the sweep has returned can
     * tell the two orders apart — hence the sample taken at the moment of the send.
     */
    #[Test]
    public function stampsOnlyBehindASendThatSucceeded(): void
    {
        $now = new DateTimeImmutable(self::NOW);
        $repository = $this->repositoryOf(
            $this->lockedAt($now, self::FIRST_ID),
            $this->lockedAt($now, self::SECOND_ID),
        );
        $sender = new RecordingAccountLockedEmailSender(
            [],
            static fn (): int => \count($repository->saved),
        );

        $this->sweep($repository, $sender, new FixedClock($now), self::FIRST_ID, self::SECOND_ID);

        // One row already persisted when the second send fires, none when the first does: each save trails
        // its own send. A reserve-then-send order would read [1, 2].
        $this->assertSame([0, 1], $sender->samples);
    }

    /**
     * The candidate query is candidacy and nothing more, so the aggregate has to be able to veto a row the
     * SQL handed over: one retired since, whose owner has no account left to look after.
     */
    #[Test]
    public function anIdentityTheAggregateRefusesIsNeverMailed(): void
    {
        $now = new DateTimeImmutable(self::NOW);

        $notInService = $this->lockedAt($now, self::FIRST_ID);
        UserMother::putOutOfService($notInService);

        $repository = $this->repositoryOf($notInService);
        $sender = new RecordingAccountLockedEmailSender();

        $this->sweep($repository, $sender, new FixedClock($now), self::FIRST_ID);

        $this->assertSame([], $sender->attempted);
        $this->assertSame([], $repository->saved);
    }

    /**
     * An id the directory returned and the repository no longer has — erased between the two statements, which
     * is routine rather than exceptional. With no `catch` left in the sweep, dropping the `instanceof` guard
     * makes this raise on `null` and take the whole tick down, so the guard is what this actually pins.
     */
    #[Test]
    public function aVanishedIdentityIsSkippedWithoutSinkingTheSweep(): void
    {
        $now = new DateTimeImmutable(self::NOW);
        $repository = $this->repositoryOf($this->lockedAt($now, self::SECOND_ID));
        $sender = new RecordingAccountLockedEmailSender();

        $this->sweep($repository, $sender, new FixedClock($now), self::FIRST_ID, self::SECOND_ID);

        $this->assertSame($this->emailsOf(self::SECOND_ID), $sender->sentTo);
    }

    /**
     * Read through the aggregate's own predicate, with a lockout tripped again: a stamp is older than the cutoff or it
     * is not, so bracketing it on either side of an instant pins it to exactly that instant.
     */
    private function assertAllStampedAt(DateTimeImmutable $instant, InMemoryUserRepository $repository): void
    {
        foreach ($repository->saved as $user) {
            $user->clearLockout();

            for ($attempt = 0; $attempt < User::MAX_FAILED_ATTEMPTS; ++$attempt) {
                $user->recordFailedAttempt($instant);
            }

            $this->assertNull($user->lockoutOwedToOwner($instant, $instant), 'the stamp is older than the tick');
            $this->assertSame(2, $user->lockoutOwedToOwner($instant, $instant->add(new DateInterval('PT1S'))));
        }
    }

    /**
     * @return array{string, string, string} the three ids in the order a tick over them serves them
     */
    private function allServed(): array
    {
        $served = $this->served([self::FIRST_ID, self::SECOND_ID, self::THIRD_ID]);
        $this->assertCount(3, $served);

        return $served;
    }
}

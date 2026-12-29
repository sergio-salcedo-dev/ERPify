<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Closure;
use DateInterval;
use DateTimeImmutable;
use Erpify\Iam\Identity\Application\NotifySecondStepNotices;
use Erpify\Iam\Identity\Application\OwedSecondStepNotice;
use Erpify\Iam\Identity\Application\SendSecondStepNoticeEmailBestEffort;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\TotpFactorMother;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;

/**
 * The notices a second factor's row owes its owner, sent from the maintenance tick: once per lock, and again when an
 * accepted code cleared enough refusals — each stamped only behind a send that reached the owner, so a mailer outage
 * never buys silence. The other administrators' alert about a lock is an obligation row of its own, never this sweep's.
 * Every mail is within the sweep's budget, and an owner whose mailbox keeps failing does not starve the others.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one test per outcome of the sweep
 * @SuppressWarnings("PHPMD.ExcessiveClassLength") the same tests
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the sweep's two read models, two repositories, mail and clock
 */
#[CoversClass(NotifySecondStepNotices::class)]
#[CoversClass(OwedSecondStepNotice::class)]
final class NotifySecondStepNoticesTest extends TestCase
{
    private const string NOW = '2041-03-07T10:15:20+00:00';

    private const string OTHER_ADMIN_ID = '0190f500-0000-7000-8000-0000000000a9';

    private const string OTHER_OWNER_ID = '0190f500-0000-7000-8000-0000000000aa';

    private const string OTHER_OWNER_EMAIL = 'other-owner@erpify.test';

    private const string THIRD_OWNER_ID = '0190f500-0000-7000-8000-0000000000ab';

    private const int SEED = 20_261_202;

    protected function setUp(): void
    {
        parent::setUp();
        SystemClock::set(FixedClock::at(self::NOW));
    }

    #[Test]
    public function aLockIsToldToItsOwnerOnceAndStamped(): void
    {
        $factor = $this->lockedFactor();
        $emails = new RecordingSecondStepNoticeEmailSender();

        $this->sweep(UserMother::create(), $factor, $emails)->notifyOwners();
        $this->sweep(UserMother::create(), $factor, $emails)->notifyOwners();

        $this->assertSame(['lock ' . UserMother::DEFAULT_EMAIL], $emails->sent, 'once per lock');
        $this->assertFalse($factor->awaitsLockNotice());
    }

    /**
     * The lock's two audiences are stamped apart: this sweep tells the owner and stamps the owner's notice alone, so
     * an administrator reached elsewhere never discharges it and the owner's dead mailbox leaves it owed.
     */
    #[Test]
    public function anAdministratorsLockIsToldToTheOwnerAloneAndStaysOwedWhenTheOwnerIsNotReached(): void
    {
        $factor = $this->lockedFactor();
        $emails = new RecordingSecondStepNoticeEmailSender();
        $emails->failFor = [UserMother::DEFAULT_EMAIL];

        $this->sweep(UserMother::create(), $factor, $emails)->notifyOwners();

        $this->assertSame([], $emails->sent, 'the administrators are not alerted from here');
        $this->assertTrue($factor->awaitsLockNotice(), 'the owner was not reached, so the lock is still owed to them');

        $emails->failFor = [];
        $this->sweep(UserMother::create(), $factor, $emails, at: '2041-03-07T10:20:20+00:00')->notifyOwners();

        $this->assertSame(['lock ' . UserMother::DEFAULT_EMAIL], $emails->sent);
        $this->assertFalse($factor->awaitsLockNotice());
    }

    #[Test]
    public function aFailedSendStampsNothingSoTheNextTickTriesAgain(): void
    {
        $factor = $this->lockedFactor();

        $emails = new RecordingSecondStepNoticeEmailSender(new RuntimeException('smtp is down'));

        $this->sweep(UserMother::create(), $factor, $emails)->notifyOwners();

        $this->assertTrue($factor->awaitsLockNotice());
    }

    /**
     * A mailbox that keeps refusing is tried after five minutes, then ten, and not on every tick; and a notice that
     * arrives ends the wait.
     */
    #[Test]
    public function aFailedSendPutsTheOwnersNoticesOffForLongerEachTime(): void
    {
        $factor = $this->lockedFactor();
        $emails = new RecordingSecondStepNoticeEmailSender();
        $emails->failFor = [UserMother::DEFAULT_EMAIL];
        $attempts = 0;
        $emails->onAttempt = static function () use (&$attempts): void {
            ++$attempts;
        };
        $start = new DateTimeImmutable(self::NOW);
        $tried = [];

        for ($minute = 0; $minute <= 45; $minute += 5) {
            $before = $attempts;
            $at = $start->add(new DateInterval("PT{$minute}M"))->format('c');
            $this->sweep(UserMother::create(), $factor, $emails, at: $at)->notifyOwners();

            if ($attempts > $before) {
                $tried[] = $minute;
            }
        }

        $this->assertSame([0, 5, 15, 35], $tried);

        $emails->failFor = [];
        $this->sweep(UserMother::create(), $factor, $emails, at: '2041-03-07T12:15:20+00:00')->notifyOwners();
        $this->assertFalse($factor->awaitsLockNotice());
        $this->assertFalse($factor->holdsNoticesAt($start), 'the wait outlived the notice');
    }

    #[Test]
    public function anAcceptedCodeThatClearedRefusalsIsToldToTheOwner(): void
    {
        $factor = TotpFactorMother::enabledFor();

        for ($refusal = 0; $refusal < TotpFactor::CLEARED_FAILURES_NOTICE_THRESHOLD; ++$refusal) {
            $factor->recordRefusedCode($this->now());
        }

        $factor->acceptCode(59_000_010, $this->now());
        $emails = new RecordingSecondStepNoticeEmailSender();

        $this->sweep(UserMother::create(), $factor, $emails)->notifyOwners();

        $this->assertSame(['cleared ' . UserMother::DEFAULT_EMAIL], $emails->sent);
        $this->assertSame([UserMother::DEFAULT_ID], \array_column($emails->recipients, 'userId'));
        $this->assertSame(0, $factor->clearedFailuresPendingNotice());
    }

    /**
     * Refusals cleared again while the notice is in flight were never reported by it: the stamp discharges the number
     * the notice counted, and the rest stays owed for the next tick.
     */
    #[Test]
    public function refusalsClearedWhileTheNoticeIsInFlightStayOwed(): void
    {
        $factor = TotpFactorMother::enabledFor();
        $this->clearRefusals($factor, 59_000_010);

        $emails = new RecordingSecondStepNoticeEmailSender();
        $emails->onSend = function () use ($factor): void {
            $this->clearRefusals($factor, 59_000_020);
        };

        $this->sweep(UserMother::create(), $factor, $emails)->notifyOwners();

        $this->assertSame(['cleared ' . UserMother::DEFAULT_EMAIL], $emails->sent);
        $this->assertSame(
            TotpFactor::CLEARED_FAILURES_NOTICE_THRESHOLD,
            $factor->clearedFailuresPendingNotice(),
            'the refusals cleared during the send were discharged by a notice that never reported them',
        );
    }

    #[Test]
    public function anIdentityGoneSinceItWasListedIsToldNothing(): void
    {
        $emails = new RecordingSecondStepNoticeEmailSender();

        $this->sweep(null, $this->lockedFactor(), $emails)->notifyOwners();

        $this->assertSame([], $emails->sent);
    }

    #[Test]
    public function aFactorThatOwesNothingIsToldNothing(): void
    {
        $emails = new RecordingSecondStepNoticeEmailSender();

        $this->sweep(UserMother::create(), TotpFactorMother::enabledFor(), $emails)->notifyOwners();

        $this->assertSame([], $emails->sent);
    }

    /**
     * A factor deleted while its notice was in flight — a disable, a reset, an erasure — stamps nothing: there is no
     * row left to stamp, and none is recreated.
     */
    #[Test]
    public function aFactorDeletedWhileItsNoticeIsInFlightStampsNothing(): void
    {
        $factor = $this->lockedFactor();
        $factors = new InMemoryTotpFactorRepository($factor);
        $emails = new RecordingSecondStepNoticeEmailSender();
        $emails->onSend = static function () use ($factors, $factor): void {
            $factors->remove($factor);
        };

        $this->sweep(UserMother::create(), $factor, $emails, $factors)->notifyOwners();

        $this->assertSame(['lock ' . UserMother::DEFAULT_EMAIL], $emails->sent);
        $this->assertSame([], $factors->saved, 'a deleted factor was written back');
    }

    #[Test]
    public function anIdentityErasedWhileItsNoticeIsInFlightStampsNothing(): void
    {
        $factor = $this->lockedFactor();
        $factors = new InMemoryTotpFactorRepository($factor);
        $users = new InMemoryUserRepository(UserMother::create());
        $emails = new RecordingSecondStepNoticeEmailSender();
        $emails->onSend = static function () use ($users): void {
            $users->goneUnderLock = true;
        };

        $this->sweep(UserMother::create(), $factor, $emails, $factors, $users)->notifyOwners();

        $this->assertSame([], $factors->saved);
        $this->assertTrue($factor->awaitsLockNotice());
    }

    /**
     * The budget is read before each of a candidate's mails: one that runs out between two of them stops there, and
     * the stamp discharges what was told and nothing more, so the mail not sent stays owed for the next tick.
     */
    #[Test]
    public function aBudgetSpentBetweenTwoMailsOfOneOwnerDischargesOnlyWhatWasTold(): void
    {
        $factor = TotpFactorMother::enabledFor();
        $this->clearRefusals($factor, 59_000_010);
        $factor->replaceRecoveryCodes(['digest-one'], $this->now());
        $factor->acceptRecoveryCode('digest-one', $this->now());

        $clock = ManualClock::at(self::NOW);
        $emails = new RecordingSecondStepNoticeEmailSender();
        $emails->onAttempt = $this->spending($clock, 'PT16S');

        $this->sweepOver(
            [UserMother::DEFAULT_ID],
            new InMemoryUserRepository(UserMother::create()),
            new InMemoryTotpFactorRepository($factor),
            $emails,
            $clock,
        )->notifyOwners();

        $this->assertSame(['cleared ' . UserMother::DEFAULT_EMAIL], $emails->sent, 'the second mail was past budget');
        $this->assertSame(0, $factor->clearedFailuresPendingNotice());
        $this->assertSame(1, $factor->recoveryCodesUsedPendingNotice(), 'a use nobody was told of was discharged');
    }

    /**
     * Past its wall-clock budget the sweep makes no further send, and the first send it refuses ends the tick: the
     * owner it did not reach is neither mailed nor stamped.
     */
    #[Test]
    public function pastItsBudgetTheSweepLeavesTheRestOwedForTheNextTick(): void
    {
        [$users, $factors] = $this->twoLockedOwners();
        $third = $this->lockedFactor(self::THIRD_OWNER_ID);
        $factors->save($third);
        $users->seeded[] = UserMother::create(self::THIRD_OWNER_ID, 'third-owner@erpify.test');
        $clock = ManualClock::at(self::NOW);
        $emails = new RecordingSecondStepNoticeEmailSender();
        $emails->onAttempt = $this->spending($clock, 'PT16S');

        $owed = [UserMother::DEFAULT_ID, self::OTHER_OWNER_ID, self::THIRD_OWNER_ID];
        [$served, $refused, $neverRead] = $this->inServedOrder($owed);

        $this->sweepOver($owed, $users, $factors, $emails, $clock)->notifyOwners();

        $this->assertCount(1, $emails->sent);
        $read = \array_values(\array_unique($users->forUpdateCalls));
        $this->assertSame([$served, $refused], $read, 'the first refusal ended the tick');
        $factorOf = fn (string $owner): TotpFactor => $factors->findByUserIdForUpdate($owner)
            ?? $this->fail('no factor');
        $this->assertFalse($factorOf($served)->awaitsLockNotice());
        $this->assertTrue($factorOf($refused)->awaitsLockNotice());
        $this->assertTrue($factorOf($neverRead)->awaitsLockNotice());
    }

    /**
     * An owner whose mailbox hangs for a whole budget spends the ticks it is due in, never every tick, and the owner
     * behind it is told.
     */
    #[Test]
    public function anOwnerWhoseSendAlwaysFailsDoesNotStarveTheOthersAcrossTicks(): void
    {
        [$users, $factors, $hanging, $behind] = $this->twoLockedOwners();
        $clock = ManualClock::at(self::NOW);
        $emails = new RecordingSecondStepNoticeEmailSender();
        $emails->failFor = [UserMother::DEFAULT_EMAIL];
        $emails->onAttempt = static function (string $recipient) use ($clock): void {
            if (UserMother::DEFAULT_EMAIL === $recipient) {
                $clock->advance('PT16S');
            }
        };
        $sweep = $this->sweepOver([UserMother::DEFAULT_ID, self::OTHER_OWNER_ID], $users, $factors, $emails, $clock);

        for ($tick = 0; $tick < 4; ++$tick) {
            $sweep->notifyOwners();
        }

        $this->assertSame(['lock ' . self::OTHER_OWNER_EMAIL], $emails->sent);
        $this->assertFalse($behind->awaitsLockNotice());
        $this->assertTrue($hanging->awaitsLockNotice());
    }

    /**
     * Two owners, each owing a lock notice; the default owner's factor comes before the other's.
     *
     * @return array{InMemoryUserRepository, InMemoryTotpFactorRepository, TotpFactor, TotpFactor}
     */
    private function twoLockedOwners(): array
    {
        $first = $this->lockedFactor();
        $second = $this->lockedFactor(self::OTHER_OWNER_ID);
        $users = new InMemoryUserRepository(UserMother::create());
        $users->seeded[] = UserMother::create(self::OTHER_OWNER_ID, self::OTHER_OWNER_EMAIL);

        return [$users, new InMemoryTotpFactorRepository($first, $second), $first, $second];
    }

    /**
     * @param list<string> $owed the owners the directory hands over
     */
    private function sweepOver(
        array $owed,
        InMemoryUserRepository $users,
        InMemoryTotpFactorRepository $factors,
        RecordingSecondStepNoticeEmailSender $emails,
        ManualClock $clock,
    ): NotifySecondStepNotices {
        return new NotifySecondStepNotices(
            new FixedSecondStepNoticeDirectory($owed),
            $users,
            $factors,
            new SendSecondStepNoticeEmailBestEffort($emails, new NullLogger()),
            new InlineTransactionManager(),
            $clock,
            $this->randomizer(),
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

    /** @return Closure(): void advancing `$clock` by `$interval` on each send attempt */
    private function spending(ManualClock $clock, string $interval): Closure
    {
        return static function () use ($clock, $interval): void {
            $clock->advance($interval);
        };
    }

    private function clearRefusals(TotpFactor $factor, int $acceptedStep): void
    {
        for ($refusal = 0; $refusal < TotpFactor::CLEARED_FAILURES_NOTICE_THRESHOLD; ++$refusal) {
            $factor->recordRefusedCode($this->now());
        }

        $factor->acceptCode($acceptedStep, $this->now());
    }

    private function sweep(
        ?User $owner,
        TotpFactor $factor,
        RecordingSecondStepNoticeEmailSender $emails,
        ?InMemoryTotpFactorRepository $factors = null,
        ?InMemoryUserRepository $users = null,
        string $at = self::NOW,
    ): NotifySecondStepNotices {
        // The subject reads the injected clock and the aggregates the ambient one: both stand at the tick.
        SystemClock::set(FixedClock::at($at));
        $directory = new FixedSecondStepNoticeDirectory(
            [UserMother::DEFAULT_ID],
            [UserMother::DEFAULT_ID => UserMother::DEFAULT_EMAIL, self::OTHER_ADMIN_ID => 'other-admin@erpify.test'],
        );

        return new NotifySecondStepNotices(
            $directory,
            $users ?? new InMemoryUserRepository($owner),
            $factors ?? new InMemoryTotpFactorRepository($factor),
            new SendSecondStepNoticeEmailBestEffort($emails, new NullLogger()),
            new InlineTransactionManager(),
            FixedClock::at($at),
            $this->randomizer(),
        );
    }

    private function lockedFactor(string $ownerId = UserMother::DEFAULT_ID): TotpFactor
    {
        $factor = TotpFactorMother::enabledFor($ownerId);

        for ($refusal = 0; $refusal < TotpFactor::MAX_FAILED_CODES; ++$refusal) {
            $factor->recordRefusedCode($this->now());
        }

        return $factor;
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::NOW);
    }
}

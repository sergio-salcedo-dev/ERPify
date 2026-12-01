<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use DateTimeImmutable;
use Erpify\Iam\Identity\Application\NotifySecondStepNotices;
use Erpify\Iam\Identity\Application\OwedSecondStepNotice;
use Erpify\Iam\Identity\Application\SendSecondStepNoticeEmailBestEffort;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\TotpFactorMother;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * The notices a second factor's row owes, sent from the maintenance tick: the owner once per lock — a lock a recovery
 * code lifted first included — the other active administrators too when the locked identity holds `ADMIN`, the owner
 * again when an accepted code cleared enough refusals — each stamped only behind a send that reached someone, so a
 * mailer outage never buys silence.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the sweep's two read models, two repositories, mail and clock
 */
#[CoversClass(NotifySecondStepNotices::class)]
#[CoversClass(OwedSecondStepNotice::class)]
final class NotifySecondStepNoticesTest extends TestCase
{
    private const string NOW = '2041-03-07T10:15:20+00:00';

    private const string OTHER_ADMIN_ID = '0190f500-0000-7000-8000-0000000000a9';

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

    #[Test]
    public function anAdministratorsLockAlsoAlertsTheOtherActiveAdministrators(): void
    {
        $emails = new RecordingSecondStepNoticeEmailSender();

        $this->sweep(UserMother::create(roles: [Role::ADMIN]), $this->lockedFactor(), $emails)->notifyOwners();

        $this->assertSame(['lock ' . UserMother::DEFAULT_EMAIL, 'alert other-admin@erpify.test'], $emails->sent);
    }

    /**
     * A recovery code that lifts the lock before the tick does not discharge it: the owner is told the lock in the
     * past tense, beside the refusals it cleared and the code's use, and the other administrators are alerted.
     */
    #[Test]
    public function aLockLiftedByARecoveryCodeBeforeTheTickIsStillToldAndAlerted(): void
    {
        $factor = $this->lockedFactor();
        $factor->replaceRecoveryCodes(['digest-a'], $this->now());
        $factor->acceptRecoveryCode('digest-a', $this->now());

        $emails = new RecordingSecondStepNoticeEmailSender();

        $this->sweep(UserMother::create(roles: [Role::ADMIN]), $factor, $emails)->notifyOwners();

        $this->assertSame(
            [
                'lifted-lock ' . UserMother::DEFAULT_EMAIL,
                'alert other-admin@erpify.test',
                'recovery ' . UserMother::DEFAULT_EMAIL,
            ],
            $emails->sent,
            'the lifted lock is one mail to its owner, standing for the refusals it cleared',
        );
        $this->assertFalse($factor->awaitsLockNotice(), 'the notice discharged the lifted lock');
        $this->assertSame(0, $factor->clearedFailuresPendingNotice(), 'and the refusals it told');
    }

    /**
     * The owner's mail about a lifted lock is what tells the refusals it cleared, so when that mail fails the refusals
     * stay owed even though an administrator was reached and the lock counts as told: the next tick tells the owner
     * the refusals on their own.
     */
    #[Test]
    public function aLiftedLockWhoseOwnersMailFailedLeavesTheClearedRefusalsOwed(): void
    {
        $factor = $this->lockedFactor();
        $factor->replaceRecoveryCodes(['digest-a'], $this->now());
        $factor->acceptRecoveryCode('digest-a', $this->now());

        $emails = new RecordingSecondStepNoticeEmailSender();
        $emails->failFor = [UserMother::DEFAULT_EMAIL];

        $this->sweep(UserMother::create(roles: [Role::ADMIN]), $factor, $emails)->notifyOwners();

        $this->assertSame(['alert other-admin@erpify.test'], $emails->sent);
        $this->assertFalse($factor->awaitsLockNotice(), 'an administrator was reached, so the lock was told');
        $this->assertSame(TotpFactor::MAX_FAILED_CODES, $factor->clearedFailuresPendingNotice());
    }

    #[Test]
    public function aFailedSendStampsNothingSoTheNextTickTriesAgain(): void
    {
        $factor = $this->lockedFactor();

        $emails = new RecordingSecondStepNoticeEmailSender(new RuntimeException('smtp is down'));

        $this->sweep(UserMother::create(), $factor, $emails)->notifyOwners();

        $this->assertTrue($factor->awaitsLockNotice());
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
    ): NotifySecondStepNotices {
        $directory = new FixedSecondStepNoticeDirectory(
            [UserMother::DEFAULT_ID],
            [UserMother::DEFAULT_ID => UserMother::DEFAULT_EMAIL, self::OTHER_ADMIN_ID => 'other-admin@erpify.test'],
        );

        return new NotifySecondStepNotices(
            $directory,
            $users ?? new InMemoryUserRepository($owner),
            $factors ?? new InMemoryTotpFactorRepository($factor),
            $directory,
            new SendSecondStepNoticeEmailBestEffort($emails, new NullLogger()),
            new InlineTransactionManager(),
            FixedClock::at(self::NOW),
        );
    }

    private function lockedFactor(): TotpFactor
    {
        $factor = TotpFactorMother::enabledFor();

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

<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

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
use Random\Randomizer;

/**
 * A second-step lock a recovery code lifted before the tick is still owed its owner's notice: one past-tense mail that
 * stands for the refusals the code cleared, and the lock and the refusals left owed when that mail failed. The other
 * administrators' alert is an obligation row written by the refusal that locked, so the lift never reaches it.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the sweep's two read models, two repositories, mail and clock
 */
#[CoversClass(NotifySecondStepNotices::class)]
#[CoversClass(OwedSecondStepNotice::class)]
final class NotifySecondStepLiftedLockNoticesTest extends TestCase
{
    private const string NOW = '2041-03-07T10:15:20+00:00';

    private const string OTHER_ADMIN_ID = '0190f500-0000-7000-8000-0000000000a9';

    protected function setUp(): void
    {
        parent::setUp();
        SystemClock::set(FixedClock::at(self::NOW));
    }

    /**
     * A recovery code that lifts the lock before the tick does not discharge it: the owner is told the lock in one
     * past-tense mail that stands for the refusals the code cleared, and the use on its own.
     */
    #[Test]
    public function aLockLiftedByARecoveryCodeBeforeTheTickIsStillToldToItsOwner(): void
    {
        $factor = $this->lockedFactor();
        $factor->replaceRecoveryCodes(['digest-a'], $this->now());
        $factor->acceptRecoveryCode('digest-a', $this->now());

        $emails = new RecordingSecondStepNoticeEmailSender();

        $this->sweep(UserMother::create(), $factor, $emails)->notifyOwners();

        $this->assertSame(
            [
                'lifted-lock ' . UserMother::DEFAULT_EMAIL,
                'recovery ' . UserMother::DEFAULT_EMAIL,
            ],
            $emails->sent,
            'the lifted lock is one mail to its owner, standing for the refusals it cleared',
        );
        $this->assertFalse($factor->awaitsLockNotice(), 'the notice discharged the lifted lock');
        $this->assertSame(0, $factor->clearedFailuresPendingNotice(), 'and the refusals it told');
    }

    /**
     * The owner's mail about a lifted lock is what tells the lock and the refusals it cleared, so when that mail fails
     * both stay owed to the owner, whoever else heard of the lock.
     */
    #[Test]
    public function aLiftedLockWhoseOwnersMailFailedStaysOwedWithItsClearedRefusals(): void
    {
        $factor = $this->lockedFactor();
        $factor->replaceRecoveryCodes(['digest-a'], $this->now());
        $factor->acceptRecoveryCode('digest-a', $this->now());

        $emails = new RecordingSecondStepNoticeEmailSender();
        $emails->failFor = [UserMother::DEFAULT_EMAIL];

        $this->sweep(UserMother::create(), $factor, $emails)->notifyOwners();

        $this->assertSame([], $emails->sent);
        $this->assertTrue($factor->awaitsLockNotice(), 'the owner was not reached, so the lifted lock is still owed');
        $this->assertSame(TotpFactor::MAX_FAILED_CODES, $factor->clearedFailuresPendingNotice());
    }

    /**
     * A lock lifted and tripped again within the second its notice was in flight is another lock, so the notice of the
     * first leaves it owed.
     */
    #[Test]
    public function aLockTrippedInTheSameSecondAsTheOneBeingToldIsToldToo(): void
    {
        $factor = $this->lockedFactor();
        $factor->replaceRecoveryCodes(['digest-a'], $this->now());

        $emails = new RecordingSecondStepNoticeEmailSender();
        $emails->onSend = function () use ($factor): void {
            $factor->acceptRecoveryCode('digest-a', $this->now());

            for ($refusal = 0; $refusal < TotpFactor::MAX_FAILED_CODES; ++$refusal) {
                $factor->recordRefusedCode($this->now());
            }
        };

        $this->sweep(UserMother::create(), $factor, $emails)->notifyOwners();
        $this->assertTrue($factor->awaitsLockNotice(), 'the second lock was discharged by the notice of the first');

        $emails->onSend = null;
        $this->sweep(UserMother::create(), $factor, $emails)->notifyOwners();

        $this->assertCount(2, \array_keys($emails->sent, 'lock ' . UserMother::DEFAULT_EMAIL, true));
    }

    private function sweep(
        User $owner,
        TotpFactor $factor,
        RecordingSecondStepNoticeEmailSender $emails,
    ): NotifySecondStepNotices {
        $directory = new FixedSecondStepNoticeDirectory(
            [UserMother::DEFAULT_ID],
            [UserMother::DEFAULT_ID => UserMother::DEFAULT_EMAIL, self::OTHER_ADMIN_ID => 'other-admin@erpify.test'],
        );

        return new NotifySecondStepNotices(
            $directory,
            new InMemoryUserRepository($owner),
            new InMemoryTotpFactorRepository($factor),
            new SendSecondStepNoticeEmailBestEffort($emails, new NullLogger()),
            new InlineTransactionManager(),
            FixedClock::at(self::NOW),
            new Randomizer(),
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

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

/**
 * A second-step lock a recovery code lifted before the tick is still owed its notices: one past-tense mail to the
 * owner that stands for the refusals the code cleared, the other active administrators alerted for an `ADMIN`, and the
 * refusals left owed on their own when the owner's mail is the one that failed.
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
     * past-tense mail that stands for the refusals the code cleared, the use on its own, and the other administrators
     * are alerted.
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

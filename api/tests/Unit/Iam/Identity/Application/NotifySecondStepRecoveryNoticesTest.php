<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use DateTimeImmutable;
use Erpify\Iam\Identity\Application\NotifySecondStepNotices;
use Erpify\Iam\Identity\Application\OwedSecondStepNotice;
use Erpify\Iam\Identity\Application\SendSecondStepNoticeEmailBestEffort;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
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
 * The notice a recovery code's use owes its owner, sent from the maintenance tick and never from the request that
 * spent it: told once, discharged only by the number the notice counted, kept owed behind a failed send; and a code
 * that lifted a lock is told together with the refusals it cleared, so the lock's trace survives its lifting.
 *
 * @internal
 */
#[CoversClass(NotifySecondStepNotices::class)]
#[CoversClass(OwedSecondStepNotice::class)]
final class NotifySecondStepRecoveryNoticesTest extends TestCase
{
    private const string NOW = '2041-03-07T10:15:20+00:00';

    protected function setUp(): void
    {
        parent::setUp();
        SystemClock::set(FixedClock::at(self::NOW));
    }

    #[Test]
    public function aRecoveryCodeUseIsToldToItsOwnerOnceAndDischarged(): void
    {
        $factor = $this->factorHoldingCodes();
        $factor->acceptRecoveryCode('digest-one', $this->now());
        $emails = new RecordingSecondStepNoticeEmailSender();

        $this->sweep($factor, $emails)->notifyOwners();
        $this->sweep($factor, $emails)->notifyOwners();

        $this->assertSame(['recovery ' . UserMother::DEFAULT_EMAIL], $emails->sent, 'once per use');
        $this->assertSame(0, $factor->recoveryCodesUsedPendingNotice());
    }

    #[Test]
    public function aCodeThatLiftedALockIsToldWithTheRefusalsItCleared(): void
    {
        $factor = $this->factorHoldingCodes();

        for ($refusal = 0; $refusal < TotpFactor::MAX_FAILED_CODES; ++$refusal) {
            $factor->recordRefusedCode($this->now());
        }

        $factor->acceptRecoveryCode('digest-one', $this->now());
        $emails = new RecordingSecondStepNoticeEmailSender();

        $this->sweep($factor, $emails)->notifyOwners();

        $this->assertSame(
            ['cleared ' . UserMother::DEFAULT_EMAIL, 'recovery ' . UserMother::DEFAULT_EMAIL],
            $emails->sent,
            'the lifted lock is told through the refusals it cleared, the use on its own',
        );
        $this->assertFalse($factor->awaitsLockNotice());
        $this->assertSame(0, $factor->clearedFailuresPendingNotice());
        $this->assertSame(0, $factor->recoveryCodesUsedPendingNotice());
    }

    /**
     * A code spent while the notice is in flight was never reported by it: the stamp discharges the number the notice
     * counted, and the rest stays owed for the next tick.
     */
    #[Test]
    public function aCodeSpentWhileTheNoticeIsInFlightStaysOwed(): void
    {
        $factor = $this->factorHoldingCodes();
        $factor->acceptRecoveryCode('digest-one', $this->now());

        $emails = new RecordingSecondStepNoticeEmailSender();
        $emails->onSend = function () use ($factor): void {
            $factor->acceptRecoveryCode('digest-two', $this->now());
        };

        $this->sweep($factor, $emails)->notifyOwners();

        $this->assertSame(1, $factor->recoveryCodesUsedPendingNotice());
    }

    #[Test]
    public function aFailedSendLeavesTheUseOwed(): void
    {
        $factor = $this->factorHoldingCodes();
        $factor->acceptRecoveryCode('digest-one', $this->now());

        $this->sweep($factor, new RecordingSecondStepNoticeEmailSender(new RuntimeException('smtp is down')))
            ->notifyOwners();

        $this->assertSame(1, $factor->recoveryCodesUsedPendingNotice());
    }

    private function sweep(TotpFactor $factor, RecordingSecondStepNoticeEmailSender $emails): NotifySecondStepNotices
    {
        $directory = new FixedSecondStepNoticeDirectory([UserMother::DEFAULT_ID]);

        return new NotifySecondStepNotices(
            $directory,
            new InMemoryUserRepository(UserMother::create()),
            new InMemoryTotpFactorRepository($factor),
            $directory,
            new SendSecondStepNoticeEmailBestEffort($emails, new NullLogger()),
            new InlineTransactionManager(),
            FixedClock::at(self::NOW),
        );
    }

    private function factorHoldingCodes(): TotpFactor
    {
        $factor = TotpFactorMother::enabledFor();
        $factor->replaceRecoveryCodes(['digest-one', 'digest-two', 'digest-three'], $this->now());

        return $factor;
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::NOW);
    }
}

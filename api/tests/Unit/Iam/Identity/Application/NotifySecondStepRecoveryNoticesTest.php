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
use Random\Randomizer;
use RuntimeException;

/**
 * The notice a recovery code's use owes its owner, sent from the maintenance tick and never from the request that
 * spent it: told once, discharged only by the number the notice counted, kept owed behind a failed send; and a code
 * that lifted a lock is told together with the refusals it cleared, so the lock's trace survives its lifting; and a
 * factor enrolled in place of the one the notice was read from is never stamped by it.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the sweep's read models, repositories, mail double and clock
 */
#[CoversClass(NotifySecondStepNotices::class)]
#[CoversClass(OwedSecondStepNotice::class)]
final class NotifySecondStepRecoveryNoticesTest extends TestCase
{
    private const string NOW = '2041-03-07T10:15:20+00:00';

    private const string SUCCESSOR_ID = '0190f500-0000-7000-8000-0000000000f7';

    private const string SUCCESSOR_SCOPE_ID = '0190f500-0000-7000-8000-0000000000f8';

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
        $this->assertSame([1], $emails->recoveryCodeUses);
        $this->assertSame(0, $factor->recoveryCodesUsedPendingNotice());
    }

    /**
     * Two uses between ticks are one notice that says two.
     */
    #[Test]
    public function usesBetweenTwoTicksAreToldTogetherWithTheirCount(): void
    {
        $factor = $this->factorHoldingCodes();
        $factor->acceptRecoveryCode('digest-one', $this->now());
        $factor->acceptRecoveryCode('digest-two', $this->now());

        $emails = new RecordingSecondStepNoticeEmailSender();

        $this->sweep($factor, $emails)->notifyOwners();

        $this->assertSame([2], $emails->recoveryCodeUses);
        $this->assertSame(0, $factor->recoveryCodesUsedPendingNotice());
    }

    /**
     * A disable and a new enrolment while the mail is in flight leave a different row under the same identity: the
     * stamp finds it and leaves it alone, so whatever the new factor comes to owe stays owed.
     */
    #[Test]
    public function aFactorEnrolledInPlaceOfTheNoticedOneIsNotStamped(): void
    {
        $factor = $this->factorHoldingCodes();
        $factor->acceptRecoveryCode('digest-one', $this->now());

        $successor = TotpFactor::enrol(
            self::SUCCESSOR_ID,
            UserMother::DEFAULT_ID,
            self::SUCCESSOR_SCOPE_ID,
            TotpFactorMother::PLACEHOLDER_CIPHERTEXT,
            $this->now(),
        );
        $successor->enable(59_000_000, $this->now());
        $successor->replaceRecoveryCodes(['digest-new'], $this->now());
        $successor->acceptRecoveryCode('digest-new', $this->now());

        $factors = new InMemoryTotpFactorRepository($factor);
        $emails = new RecordingSecondStepNoticeEmailSender();
        $emails->onSend = static function () use ($factors, $factor, $successor): void {
            $factors->remove($factor);
            $factors->save($successor);
        };

        $this->sweep($factor, $emails, $factors)->notifyOwners();

        $this->assertSame(1, $successor->recoveryCodesUsedPendingNotice(), 'the successor was stamped for a stranger');
    }

    /**
     * One mail for one event: the lock the code lifted before the tick is told in the past tense, and that notice
     * also stands for the refusals the code cleared, which are the lock's own; the use is told on its own.
     */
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
            ['lifted-lock ' . UserMother::DEFAULT_EMAIL, 'recovery ' . UserMother::DEFAULT_EMAIL],
            $emails->sent,
            'the lifted lock is told once, standing for the refusals it cleared; the use on its own',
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
            ->notifyOwners()
        ;

        $this->assertSame(1, $factor->recoveryCodesUsedPendingNotice());
    }

    private function sweep(
        TotpFactor $factor,
        RecordingSecondStepNoticeEmailSender $emails,
        ?InMemoryTotpFactorRepository $factors = null,
    ): NotifySecondStepNotices {
        $directory = new FixedSecondStepNoticeDirectory([UserMother::DEFAULT_ID]);

        return new NotifySecondStepNotices(
            $directory,
            new InMemoryUserRepository(UserMother::create()),
            $factors ?? new InMemoryTotpFactorRepository($factor),
            new SendSecondStepNoticeEmailBestEffort($emails, new NullLogger()),
            new InlineTransactionManager(),
            FixedClock::at(self::NOW),
            new Randomizer(),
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

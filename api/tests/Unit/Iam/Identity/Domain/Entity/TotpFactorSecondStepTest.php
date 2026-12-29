<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Domain\Entity;

use DateTimeImmutable;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Domain\Exception\SecondFactorNotEnrolled;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\TotpFactorMother;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The enabled factor's wall on guessing its code: consecutive refusals counted on the row, the tenth locking the
 * second step for good, only an accepted code zeroing the count, and the two notices the row owes.
 *
 * @internal
 */
#[CoversClass(TotpFactor::class)]
final class TotpFactorSecondStepTest extends TestCase
{
    private const string AT = '2041-03-07T10:15:20+00:00';

    #[Test]
    public function theTenthConsecutiveRefusalLocksTheSecondStepAndOnlyThatOneReportsIt(): void
    {
        $factor = TotpFactorMother::enabledFor();
        $tripped = [];

        for ($refusal = 1; $refusal <= TotpFactor::MAX_FAILED_CODES + 2; ++$refusal) {
            $tripped[] = $factor->recordRefusedCode($this->at());
        }

        $this->assertSame(
            [false, false, false, false, false, false, false, false, false, true, false, false],
            $tripped,
        );
        $this->assertTrue($factor->isSecondStepLocked());
        $this->assertTrue($factor->awaitsLockNotice());
        $this->assertSame(TotpFactor::MAX_FAILED_CODES + 2, $factor->failedCodeAttempts(), 'a locked factor counts on');
    }

    #[Test]
    public function aLockedSecondStepAcceptsNoCodeAtAll(): void
    {
        $factor = $this->lockedFactor();

        $this->expectException(LogicException::class);

        $factor->acceptCode(59_000_010, $this->at());
    }

    #[Test]
    public function anAcceptedCodeZeroesTheCountAndBecomesTheLastAcceptedStep(): void
    {
        $factor = TotpFactorMother::enabledFor();
        $factor->recordRefusedCode($this->at());
        $factor->recordRefusedCode($this->at());

        $factor->acceptCode(59_000_010, $this->at());

        $this->assertSame(0, $factor->failedCodeAttempts());
        $this->assertSame(59_000_010, $factor->lastAcceptedStep());
        $this->assertSame(0, $factor->clearedFailuresPendingNotice(), 'two cleared refusals owe no notice');
    }

    #[Test]
    public function anAcceptedCodeClearingThreeOrMoreRefusalsOwesTheOwnerANotice(): void
    {
        $factor = TotpFactorMother::enabledFor();

        for ($refusal = 0; $refusal < TotpFactor::CLEARED_FAILURES_NOTICE_THRESHOLD; ++$refusal) {
            $factor->recordRefusedCode($this->at());
        }

        $factor->acceptCode(59_000_010, $this->at());

        $this->assertSame(TotpFactor::CLEARED_FAILURES_NOTICE_THRESHOLD, $factor->clearedFailuresPendingNotice());

        $factor->markClearedFailuresNoticeSent(TotpFactor::CLEARED_FAILURES_NOTICE_THRESHOLD, $this->at());

        $this->assertSame(0, $factor->clearedFailuresPendingNotice());
    }

    /**
     * A second clearing before the notice leaves is added to what is owed, and a notice discharges only the number it
     * reported: the interleaving the maintenance tick meets when an accepted code lands between its read and its
     * stamp.
     */
    #[Test]
    public function clearedRefusalsAccumulateAndANoticeDischargesOnlyWhatItTold(): void
    {
        $factor = TotpFactorMother::enabledFor();
        $this->clear($factor, 4, 59_000_010);
        $told = $factor->clearedFailuresPendingNotice();

        $this->clear($factor, 3, 59_000_020);

        $this->assertSame(7, $factor->clearedFailuresPendingNotice());

        $factor->markClearedFailuresNoticeSent($told, $this->at());

        $this->assertSame(3, $factor->clearedFailuresPendingNotice(), 'the clearing after the read is still owed');

        $factor->markClearedFailuresNoticeSent(10, $this->at());

        $this->assertSame(0, $factor->clearedFailuresPendingNotice(), 'never below zero');
    }

    #[Test]
    public function theLockNoticeIsOwedOncePerLock(): void
    {
        $factor = $this->lockedFactor();

        $lock = $factor->untoldLock();
        $this->assertSame(1, $lock);

        $factor->markLockNoticeSent($lock, $this->at());

        $this->assertFalse($factor->awaitsLockNotice());
        $this->assertFalse($factor->recordRefusedCode($this->at()), 'a refusal on a locked factor locks nothing anew');
        $this->assertFalse($factor->awaitsLockNotice(), 'and owes no second notice');
    }

    #[Test]
    public function aLockNoticeForAnotherLockStampsNothing(): void
    {
        $factor = $this->lockedFactor();

        $factor->markLockNoticeSent(2, $this->at());

        $this->assertTrue($factor->awaitsLockNotice(), 'a notice about a different lock discharged this one');
    }

    #[Test]
    public function aLateNoticeOfAnEarlierLockDoesNotOweAToldOneAgain(): void
    {
        $factor = $this->lockedFactor();
        $factor->markLockNoticeSent(1, $this->at());

        $factor->markLockNoticeSent(0, $this->at());

        $this->assertFalse($factor->awaitsLockNotice());
    }

    #[Test]
    public function aLockNoticeOnAnUnlockedFactorStampsNothing(): void
    {
        $factor = TotpFactorMother::enabledFor();

        $factor->markLockNoticeSent(0, $this->at());

        $this->assertNull($factor->secondStepLockedAt());
        $this->assertFalse($factor->awaitsLockNotice());
    }

    #[Test]
    public function aPendingEnrolmentHasNoSecondStepToCount(): void
    {
        $factor = TotpFactorMother::pendingFor();

        $this->expectException(SecondFactorNotEnrolled::class);

        $factor->recordRefusedCode($this->at());
    }

    private function clear(TotpFactor $factor, int $refusals, int $acceptedStep): void
    {
        for ($refusal = 0; $refusal < $refusals; ++$refusal) {
            $factor->recordRefusedCode($this->at());
        }

        $factor->acceptCode($acceptedStep, $this->at());
    }

    private function lockedFactor(): TotpFactor
    {
        $factor = TotpFactorMother::enabledFor();

        for ($refusal = 0; $refusal < TotpFactor::MAX_FAILED_CODES; ++$refusal) {
            $factor->recordRefusedCode($this->at());
        }

        return $factor;
    }

    private function at(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::AT);
    }
}

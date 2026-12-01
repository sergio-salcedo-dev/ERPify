<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Domain\Entity;

use DateInterval;
use DateTimeImmutable;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Domain\Exception\SecondFactorNotEnrolled;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\TotpFactorMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The recovery codes an enabled factor carries as digests: an issue replaces every earlier code, a code is spent once,
 * and spending one is the one code a locked second step still takes — it lifts the lock, zeroes the refusals and owes
 * its owner a notice, while a lock not yet told stays owed its own.
 *
 * @internal
 */
#[CoversClass(TotpFactor::class)]
final class TotpFactorRecoveryCodeTest extends TestCase
{
    private const string AT = '2041-03-07T10:15:20+00:00';

    #[Test]
    public function aHeldCodeIsSpentOnceAndOwedItsNotice(): void
    {
        $factor = $this->factorHolding(['digest-a', 'digest-b']);

        $this->assertTrue($factor->acceptRecoveryCode('digest-a', $this->at()));
        $this->assertFalse($factor->acceptRecoveryCode('digest-a', $this->at()), 'a code is spent once');
        $this->assertFalse($factor->acceptRecoveryCode('digest-unknown', $this->at()));

        $this->assertSame(1, $factor->recoveryCodesRemaining());
        $this->assertSame(1, $factor->recoveryCodesUsedPendingNotice());
    }

    #[Test]
    public function anIssueReplacesEveryEarlierCode(): void
    {
        $factor = $this->factorHolding(['digest-old']);

        $factor->replaceRecoveryCodes(['digest-new-1', 'digest-new-2'], $this->at());

        $this->assertFalse($factor->acceptRecoveryCode('digest-old', $this->at()), 'regeneration invalidates it');
        $this->assertTrue($factor->acceptRecoveryCode('digest-new-2', $this->at()));
    }

    #[Test]
    public function aRecoveryCodeLiftsTheLockAndZeroesTheRefusals(): void
    {
        $factor = $this->factorHolding(['digest-a']);

        for ($refusal = 0; $refusal < TotpFactor::MAX_FAILED_CODES; ++$refusal) {
            $factor->recordRefusedCode($this->at());
        }

        $this->assertTrue($factor->isSecondStepLocked());
        $this->assertTrue($factor->acceptRecoveryCode('digest-a', $this->at()));

        $this->assertFalse($factor->isSecondStepLocked());
        $this->assertSame(0, $factor->failedCodeAttempts());
        $this->assertSame(TotpFactor::MAX_FAILED_CODES, $factor->clearedFailuresPendingNotice());
    }

    /**
     * The lift is not the notice: a lock lifted before it was told stays owed, as the instant it tripped, until a
     * notice reports it — and whoever spent the code may not be the owner.
     */
    #[Test]
    public function aLockLiftedBeforeItWasToldStaysOwedUntilANoticeReportsIt(): void
    {
        $factor = $this->lockedHolding(['digest-a']);
        $lockedAt = $factor->secondStepLockedAt();

        $this->assertTrue($factor->acceptRecoveryCode('digest-a', $this->at()));

        $this->assertTrue($factor->awaitsLockNotice(), 'the lift discharged the lock notice');
        $this->assertSame($lockedAt, $factor->untoldLock());

        $factor->markLockNoticeSent($this->at(), $this->at());

        $this->assertFalse($factor->awaitsLockNotice());
        $this->assertNull($factor->untoldLock());
    }

    #[Test]
    public function aLockToldBeforeItWasLiftedOwesNothingMore(): void
    {
        $factor = $this->lockedHolding(['digest-a']);
        $lockedAt = $factor->secondStepLockedAt();
        $this->assertInstanceOf(DateTimeImmutable::class, $lockedAt);
        $factor->markLockNoticeSent($lockedAt, $this->at());

        $this->assertTrue($factor->acceptRecoveryCode('digest-a', $this->at()));

        $this->assertFalse($factor->awaitsLockNotice());
    }

    /**
     * Lifted, then tripped again before the tick: the one notice reports the lock in force, and discharges the lifted
     * one with it.
     */
    #[Test]
    public function aNoticeOfTheLaterLockAlsoDischargesTheLiftedOne(): void
    {
        [$factor, , $later] = $this->liftedThenLockedAgain();

        $this->assertSame($later, $factor->untoldLock(), 'the lock in force is the one to tell');

        $factor->markLockNoticeSent($later, $this->at());

        $this->assertFalse($factor->awaitsLockNotice(), 'the lifted lock outlived the notice of the later one');
    }

    #[Test]
    public function aNoticeOfTheLiftedLockAloneLeavesTheLaterOneOwed(): void
    {
        [$factor, $firstLock, $later] = $this->liftedThenLockedAgain();

        $factor->markLockNoticeSent($firstLock, $this->at());

        $this->assertSame($later, $factor->untoldLock(), 'a notice of the lifted lock told the later one');
    }

    #[Test]
    public function aRefusedRecoveryCodeLeavesTheLockAndTheCountAlone(): void
    {
        $factor = $this->factorHolding(['digest-a']);
        $factor->recordRefusedCode($this->at());

        $this->assertFalse($factor->acceptRecoveryCode('digest-b', $this->at()));

        $this->assertSame(1, $factor->failedCodeAttempts(), 'the caller counts the refusal, not the factor');
        $this->assertSame(0, $factor->recoveryCodesUsedPendingNotice());
    }

    #[Test]
    public function theNoticeDischargesOnlyWhatItTold(): void
    {
        $factor = $this->factorHolding(['digest-a', 'digest-b', 'digest-c']);
        $factor->acceptRecoveryCode('digest-a', $this->at());
        $factor->acceptRecoveryCode('digest-b', $this->at());

        $factor->markRecoveryCodeNoticeSent(1, $this->at());
        $this->assertSame(1, $factor->recoveryCodesUsedPendingNotice());

        $factor->markRecoveryCodeNoticeSent(5, $this->at());
        $this->assertSame(0, $factor->recoveryCodesUsedPendingNotice(), 'never below zero');
    }

    #[Test]
    public function aPendingFactorHoldsNoCodes(): void
    {
        $factor = TotpFactorMother::pendingFor();

        $this->assertSame(0, $factor->recoveryCodesRemaining());

        $this->expectException(SecondFactorNotEnrolled::class);
        $factor->replaceRecoveryCodes(['digest-a'], $this->at());
    }

    #[Test]
    public function aPendingFactorSpendsNoCode(): void
    {
        $this->expectException(SecondFactorNotEnrolled::class);

        TotpFactorMother::pendingFor()->acceptRecoveryCode('digest-a', $this->at());
    }

    /**
     * @param list<string> $digests
     */
    private function factorHolding(array $digests): TotpFactor
    {
        $factor = TotpFactorMother::enabledFor();
        $factor->replaceRecoveryCodes($digests, $this->at());

        return $factor;
    }

    /**
     * @param list<string> $digests
     */
    private function lockedHolding(array $digests): TotpFactor
    {
        $factor = $this->factorHolding($digests);
        $this->lock($factor, $this->at());

        return $factor;
    }

    private function lock(TotpFactor $factor, DateTimeImmutable $at): void
    {
        for ($refusal = 0; $refusal < TotpFactor::MAX_FAILED_CODES; ++$refusal) {
            $factor->recordRefusedCode($at);
        }

        $this->assertTrue($factor->isSecondStepLocked());
    }

    /**
     * A factor whose first lock a recovery code lifted untold, locked again an hour later.
     *
     * @return array{TotpFactor, DateTimeImmutable, DateTimeImmutable} the factor, the lifted lock and the later one
     */
    private function liftedThenLockedAgain(): array
    {
        $factor = $this->lockedHolding(['digest-a']);
        $firstLock = $factor->secondStepLockedAt();
        $this->assertInstanceOf(DateTimeImmutable::class, $firstLock);
        $factor->acceptRecoveryCode('digest-a', $this->at());

        $later = $this->at()->add(new DateInterval('PT1H'));
        $this->lock($factor, $later);

        return [$factor, $firstLock, $later];
    }

    private function at(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::AT);
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Domain\Entity;

use DateTimeImmutable;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\TotpFactorMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A lock a recovery code lifts before its notice went out stays owed that notice, as its ordinal: the lift
 * is not the notice, and whoever spent the code may not be the owner. A notice discharges the lock it reported and a
 * lifted one at or before it, never a later lock.
 *
 * @internal
 */
#[CoversClass(TotpFactor::class)]
final class TotpFactorLiftedLockNoticeTest extends TestCase
{
    private const string AT = '2041-03-07T10:15:20+00:00';

    /**
     * The lift is not the notice: a lock lifted before it was told stays owed until a
     * notice reports it — and whoever spent the code may not be the owner.
     */
    #[Test]
    public function aLockLiftedBeforeItWasToldStaysOwedUntilANoticeReportsIt(): void
    {
        $factor = $this->lockedHolding(['digest-a']);

        $this->assertTrue($factor->acceptRecoveryCode('digest-a', $this->at()));

        $this->assertTrue($factor->awaitsLockNotice(), 'the lift discharged the lock notice');
        $this->assertSame(1, $factor->untoldLock());

        $factor->markLockNoticeSent(1, $this->at());

        $this->assertFalse($factor->awaitsLockNotice());
        $this->assertNull($factor->untoldLock());
    }

    #[Test]
    public function aLockToldBeforeItWasLiftedOwesNothingMore(): void
    {
        $factor = $this->lockedHolding(['digest-a']);
        $factor->markLockNoticeSent(1, $this->at());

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
        $factor = $this->liftedThenLockedAgain();

        $this->assertSame(2, $factor->untoldLock(), 'the lock in force is the one to tell');

        $factor->markLockNoticeSent(2, $this->at());

        $this->assertFalse($factor->awaitsLockNotice(), 'the lifted lock outlived the notice of the later one');
    }

    #[Test]
    public function aNoticeOfTheLiftedLockAloneLeavesTheLaterOneOwed(): void
    {
        $factor = $this->liftedThenLockedAgain();

        $factor->markLockNoticeSent(1, $this->at());

        $this->assertSame(2, $factor->untoldLock(), 'a notice of the lifted lock told the later one');
    }

    /** The one a second recovery code lifted while the notice of the first was in flight was not told by it. */
    #[Test]
    public function aNoticeOfALockLeavesALaterLiftedOneOwed(): void
    {
        $factor = $this->lockedHolding(['digest-a', 'digest-b']);
        $factor->acceptRecoveryCode('digest-a', $this->at());
        $this->lock($factor, $this->at());
        $factor->acceptRecoveryCode('digest-b', $this->at());

        $factor->markLockNoticeSent(1, $this->at());

        $this->assertSame(2, $factor->untoldLock());
    }

    /**
     * A factor whose first lock a recovery code lifted untold, locked again in the same second.
     */
    private function liftedThenLockedAgain(): TotpFactor
    {
        $factor = $this->lockedHolding(['digest-a']);
        $factor->acceptRecoveryCode('digest-a', $this->at());
        $this->lock($factor, $this->at());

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
     * @param list<string> $digests
     */
    private function factorHolding(array $digests): TotpFactor
    {
        $factor = TotpFactorMother::enabledFor();
        $factor->replaceRecoveryCodes($digests, $this->at());

        return $factor;
    }

    private function at(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::AT);
    }
}

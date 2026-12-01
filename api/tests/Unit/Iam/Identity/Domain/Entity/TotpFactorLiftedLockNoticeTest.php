<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Domain\Entity;

use DateInterval;
use DateTimeImmutable;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\TotpFactorMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A lock a recovery code lifts before its notice went out stays owed that notice, as the instant it tripped: the lift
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

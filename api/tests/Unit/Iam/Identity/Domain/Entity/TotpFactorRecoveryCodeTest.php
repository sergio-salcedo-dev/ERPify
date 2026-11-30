<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Domain\Entity;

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
 * its owner a notice.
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
        $this->assertFalse($factor->awaitsLockNotice());
        $this->assertSame(0, $factor->failedCodeAttempts());
        $this->assertSame(TotpFactor::MAX_FAILED_CODES, $factor->clearedFailuresPendingNotice());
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

    private function at(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::AT);
    }
}

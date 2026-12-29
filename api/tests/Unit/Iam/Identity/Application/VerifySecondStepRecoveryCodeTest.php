<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use DateTimeImmutable;
use Erpify\Iam\Identity\Application\SecondStepVerdict;
use Erpify\Iam\Identity\Application\TotpSecretVault;
use Erpify\Iam\Identity\Application\VerifySecondStep;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Infrastructure\Security\CrockfordRecoveryCodeAlgorithm;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\TotpFactorMother;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A recovery code at the second step, presented in the same `code` field as an app code and told apart by its shape:
 * a held code is accepted and spent — once — and recorded; it is the one code a locked factor still takes, which lifts
 * the lock; a code not held (spent before, or never issued) is refused and counted like a wrong app code. Every
 * evaluated recovery code spends the budget once and never runs the app-code match. On the real algorithm and the
 * real envelope.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the real algorithms, envelope, factor and doubles the cases weave
 */
#[CoversClass(VerifySecondStep::class)]
final class VerifySecondStepRecoveryCodeTest extends TestCase
{
    private const string NOW = '2041-03-07T10:15:20+00:00';

    private const string SECRET = 'twenty-bytes-secret!';

    private TotpSecretVault $vault;

    private CountingTotpAlgorithm $totp;

    private RecordingSecondFactorCodeBudget $budget;

    private RecordingAuditLogger $audit;

    /** @var list<string> */
    private array $codes = [];

    protected function setUp(): void
    {
        parent::setUp();
        SystemClock::set(FixedClock::at(self::NOW));
        $this->vault = SecondStepDoubles::vault();
        $this->totp = new CountingTotpAlgorithm();
        $this->budget = new RecordingSecondFactorCodeBudget();
        $this->audit = new RecordingAuditLogger();
    }

    #[Test]
    public function aHeldRecoveryCodeIsAcceptedSpentAndRecorded(): void
    {
        $factor = $this->factorHoldingCodes();
        $lastAcceptedStep = $factor->lastAcceptedStep();
        $factor->recordRefusedCode($this->now());

        $this->assertSame(SecondStepVerdict::Accepted, $this->verify($factor, $this->code(0)));

        $this->assertSame(9, $factor->recoveryCodesRemaining());
        $this->assertSame(0, $factor->failedCodeAttempts());
        $this->assertSame($lastAcceptedStep, $factor->lastAcceptedStep(), 'a recovery code moves no time step');
        $this->assertSame(1, $factor->recoveryCodesUsedPendingNotice(), 'its owner is owed a notice');
        $this->assertSame(['SECOND_FACTOR_RECOVERY_CODE_USED'], \array_column($this->audit->records, 'action'));
        $this->assertSame([[]], \array_column($this->audit->records, 'metadata'), 'the row carries no code');
        $this->assertSame([UserMother::DEFAULT_ID], $this->budget->spentFor);
        $this->assertSame(0, $this->totp->matches, 'a recovery code is never matched as an app code');
    }

    #[Test]
    public function aRecoveryCodeIsAcceptedOnceAndRefusedAndCountedTheSecondTime(): void
    {
        $factor = $this->factorHoldingCodes();

        $this->assertSame(SecondStepVerdict::Accepted, $this->verify($factor, $this->code(3)));
        $this->assertSame(SecondStepVerdict::Refused, $this->verify($factor, $this->code(3)));

        $this->assertSame(1, $factor->failedCodeAttempts());
        $this->assertSame(
            ['SECOND_FACTOR_RECOVERY_CODE_USED', 'SECOND_FACTOR_CODE_REFUSED'],
            \array_column($this->audit->records, 'action'),
        );
    }

    #[Test]
    public function aLockedFactorAcceptsARecoveryCodeAndIsUnlocked(): void
    {
        $factor = $this->lockedFactorHoldingCodes();

        $this->assertSame(SecondStepVerdict::Accepted, $this->verify($factor, \strtolower($this->code(1))));

        $this->assertFalse($factor->isSecondStepLocked());
        $this->assertSame(0, $factor->failedCodeAttempts());
        $this->assertSame(TotpFactor::MAX_FAILED_CODES, $factor->clearedFailuresPendingNotice());
    }

    #[Test]
    public function aRecoveryCodeNeverIssuedIsRefusedAndCountedEvenWhenLocked(): void
    {
        $factor = $this->lockedFactorHoldingCodes();

        $this->assertSame(SecondStepVerdict::Refused, $this->verify($factor, '7KQ2-M9XH-410A'));

        $this->assertTrue($factor->isSecondStepLocked());
        $this->assertSame(TotpFactor::MAX_FAILED_CODES + 1, $factor->failedCodeAttempts());
        $this->assertSame(10, $factor->recoveryCodesRemaining());
        $this->assertSame(['SECOND_FACTOR_CODE_REFUSED'], \array_column($this->audit->records, 'action'));
    }

    /**
     * The tenth consecutive refusal locks the factor whichever kind of code it was.
     */
    #[Test]
    public function aTenthRefusedRecoveryCodeLocksTheFactor(): void
    {
        $factor = $this->factorHoldingCodes();

        for ($refusal = 1; $refusal < TotpFactor::MAX_FAILED_CODES; ++$refusal) {
            $factor->recordRefusedCode($this->now());
        }

        $this->assertSame(SecondStepVerdict::Refused, $this->verify($factor, '7KQ2-M9XH-410A'));

        $this->assertTrue($factor->isSecondStepLocked());
        $this->assertSame(
            ['SECOND_FACTOR_CODE_REFUSED', 'SECOND_FACTOR_LOCKED'],
            \array_column($this->audit->records, 'action'),
        );
    }

    private function verify(TotpFactor $factor, string $code): SecondStepVerdict
    {
        return (new VerifySecondStep(
            new InMemoryUserRepository(UserMother::create()),
            new InMemoryTotpFactorRepository($factor),
            $this->totp,
            new CrockfordRecoveryCodeAlgorithm(),
            $this->vault,
            $this->budget,
            IdentityAudits::to($this->audit),
            new InlineTransactionManager(),
            FixedClock::at(self::NOW),
            new InMemoryOwedAdministratorAlertRepository(),
        ))->verify(UserMother::DEFAULT_ID, $code);
    }

    private function factorHoldingCodes(): TotpFactor
    {
        $factor = TotpFactorMother::pendingFor(
            sealedSecret: $this->vault->seal(TotpFactorMother::DEFAULT_SCOPE_ID, UserMother::DEFAULT_ID, self::SECRET),
        );
        $factor->enable(59_000_000, $this->now());

        $issued = (new CrockfordRecoveryCodeAlgorithm())->issue(self::SECRET);
        $factor->replaceRecoveryCodes($issued->digests, $this->now());
        $this->codes = $issued->codes;

        return $factor;
    }

    private function lockedFactorHoldingCodes(): TotpFactor
    {
        $factor = $this->factorHoldingCodes();

        for ($refusal = 0; $refusal < TotpFactor::MAX_FAILED_CODES; ++$refusal) {
            $factor->recordRefusedCode($this->now());
        }

        return $factor;
    }

    private function code(int $position): string
    {
        $code = $this->codes[$position] ?? null;
        $this->assertIsString($code);

        return $code;
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::NOW);
    }
}

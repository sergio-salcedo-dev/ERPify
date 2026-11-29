<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use DateTimeImmutable;
use Erpify\Iam\Identity\Application\SecondStepVerdict;
use Erpify\Iam\Identity\Application\TotpSecretVault;
use Erpify\Iam\Identity\Application\VerifySecondStep;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Infrastructure\Security\Rfc6238TotpAlgorithm;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\ErrorContract\Domain\Exception\RateLimitExceeded;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\TotpFactorMother;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The second step's one decision: nothing is evaluated without an enabled factor and a code; an accepted code is
 * spent; and every refusal — wrong, replayed, malformed, out of window, or presented to a locked factor — does the
 * same work (one budget spend, one match, one count, one audit row), which is what keeps a refusal's kind out of
 * its cost. The verdicts are counted on the real algorithm and the real envelope.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the real algorithm, envelope, factor and doubles the cases weave
 */
#[CoversClass(VerifySecondStep::class)]
final class VerifySecondStepTest extends TestCase
{
    private const string NOW = '2041-03-07T10:15:20+00:00';

    private const string SECRET = 'twenty-bytes-secret!';

    private TotpSecretVault $vault;

    private CountingTotpAlgorithm $totp;

    private RecordingSecondFactorCodeBudget $budget;

    private RecordingAuditLogger $audit;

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
    public function anIdentityWithoutAnEnabledFactorIsNotAskedAndNothingIsEvaluated(): void
    {
        $pending = TotpFactorMother::pendingFor();

        $this->assertSame(SecondStepVerdict::NotRequired, $this->verify(null, '123456'));
        $this->assertSame(SecondStepVerdict::NotRequired, $this->verify($pending, '123456'));
        $this->assertNothingWasEvaluated();
    }

    #[Test]
    public function anEnabledFactorWithoutACodeEvaluatesNothing(): void
    {
        $factor = $this->enabledFactor();

        $this->assertSame(SecondStepVerdict::Missing, $this->verify($factor, null));
        $this->assertSame(SecondStepVerdict::Missing, $this->verify($factor, ''));
        $this->assertNothingWasEvaluated();
        $this->assertSame(0, $factor->failedCodeAttempts());
    }

    #[Test]
    public function aFreshCodeIsAcceptedSpentAndBecomesTheLastAcceptedStep(): void
    {
        $factor = $this->enabledFactor();
        $factor->recordRefusedCode(new DateTimeImmutable(self::NOW));

        $this->assertSame(SecondStepVerdict::Accepted, $this->verify($factor, $this->codeAt($this->step())));

        $this->assertSame($this->step(), $factor->lastAcceptedStep());
        $this->assertSame(0, $factor->failedCodeAttempts());
        $this->assertSame([UserMother::DEFAULT_ID], $this->budget->spentFor);
        $this->assertSame([], $this->audit->records);
    }

    #[Test]
    #[DataProvider('provideEveryRefusalDoesTheSameWorkCases')]
    public function everyRefusalDoesTheSameWork(string $kind): void
    {
        $factor = 'replayed' === $kind ? $this->enabledFactor($this->step()) : $this->enabledFactor();

        $this->assertSame(SecondStepVerdict::Refused, $this->verify($factor, $this->refusedCode($kind)));

        $this->assertRefusalWork($factor, 1);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideEveryRefusalDoesTheSameWorkCases(): iterable
    {
        yield 'a wrong code' => ['wrong'];
        yield 'a code already accepted once' => ['replayed'];
        yield 'a code that is not six digits' => ['malformed'];
        yield 'a code outside the window' => ['outside'];
    }

    #[Test]
    public function aLockedFactorRefusesTheRightCodeWithTheSameWork(): void
    {
        $factor = $this->enabledFactor();

        for ($refusal = 0; $refusal < TotpFactor::MAX_FAILED_CODES; ++$refusal) {
            $factor->recordRefusedCode(new DateTimeImmutable(self::NOW));
        }

        $this->assertSame(SecondStepVerdict::Refused, $this->verify($factor, $this->codeAt($this->step())));

        $this->assertRefusalWork($factor, TotpFactor::MAX_FAILED_CODES + 1);
        $this->assertNotSame($this->step(), $factor->lastAcceptedStep(), 'the right code was not spent');
    }

    #[Test]
    public function theTenthRefusalLocksTheFactorAndRecordsTheLock(): void
    {
        $factor = $this->enabledFactor();

        for ($refusal = 1; $refusal < TotpFactor::MAX_FAILED_CODES; ++$refusal) {
            $factor->recordRefusedCode(new DateTimeImmutable(self::NOW));
        }

        $this->verify($factor, $this->refusedCode('wrong'));

        $this->assertTrue($factor->isSecondStepLocked());
        $this->assertSame(
            ['SECOND_FACTOR_CODE_REFUSED', 'SECOND_FACTOR_LOCKED'],
            \array_column($this->audit->records, 'action'),
        );
    }

    #[Test]
    public function aSpentBudgetRefusesBeforeAnythingIsMatchedOrCounted(): void
    {
        $factor = $this->enabledFactor();
        $this->budget = new RecordingSecondFactorCodeBudget(new RateLimitExceeded(60, 10, 0, UserMother::DEFAULT_ID));

        try {
            $this->verify($factor, $this->codeAt($this->step()));
            $this->fail('A spent budget must refuse.');
        } catch (RateLimitExceeded) {
            $this->assertSame(0, $this->totp->matches);
            $this->assertSame(0, $factor->failedCodeAttempts());
            $this->assertSame([], $this->audit->records);
        }
    }

    private function assertRefusalWork(TotpFactor $factor, int $expectedCount): void
    {
        $this->assertSame(1, $this->totp->matches, 'one match per evaluated code, refused or not');
        $this->assertSame([UserMother::DEFAULT_ID], $this->budget->spentFor, 'one budget spend per evaluated code');
        $this->assertSame($expectedCount, $factor->failedCodeAttempts());
        $this->assertSame(['SECOND_FACTOR_CODE_REFUSED'], \array_column($this->audit->records, 'action'));
        $this->assertSame([[]], \array_column($this->audit->records, 'metadata'), 'a refusal row carries no code');
    }

    private function assertNothingWasEvaluated(): void
    {
        $this->assertSame(0, $this->totp->matches);
        $this->assertSame([], $this->budget->spentFor);
        $this->assertSame([], $this->audit->records);
    }

    private function verify(?TotpFactor $factor, ?string $code): SecondStepVerdict
    {
        $factors = null === $factor ? new InMemoryTotpFactorRepository() : new InMemoryTotpFactorRepository($factor);

        $verifier = new VerifySecondStep(
            $factors,
            $this->totp,
            $this->vault,
            $this->budget,
            $this->audit,
            new InlineTransactionManager(),
            FixedClock::at(self::NOW),
        );

        return $verifier->verifyHeld(UserMother::DEFAULT_ID, $code);
    }

    private function enabledFactor(?int $acceptedStep = null): TotpFactor
    {
        $factor = TotpFactorMother::pendingFor(
            sealedSecret: $this->vault->seal(TotpFactorMother::DEFAULT_SCOPE_ID, UserMother::DEFAULT_ID, self::SECRET),
        );
        $factor->enable($acceptedStep ?? $this->step() - 5, new DateTimeImmutable(self::NOW));

        return $factor;
    }

    private function refusedCode(string $kind): string
    {
        return match ($kind) {
            'replayed' => $this->codeAt($this->step()),
            'malformed' => '12ab',
            'outside' => $this->codeAt($this->step() + 3),
            default => $this->wrongCode(),
        };
    }

    private function wrongCode(): string
    {
        $window = [$this->codeAt($this->step() - 1), $this->codeAt($this->step()), $this->codeAt($this->step() + 1)];

        return \in_array('000000', $window, true) ? '111111' : '000000';
    }

    private function step(): int
    {
        return \intdiv((new DateTimeImmutable(self::NOW))->getTimestamp(), Rfc6238TotpAlgorithm::PERIOD_SECONDS);
    }

    private function codeAt(int $step): string
    {
        return (new Rfc6238TotpAlgorithm())->codeAt(self::SECRET, $step);
    }
}

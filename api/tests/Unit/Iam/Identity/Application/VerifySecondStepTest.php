<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use DateInterval;
use DateTimeImmutable;
use Erpify\Iam\Identity\Application\SecondStepVerdict;
use Erpify\Iam\Identity\Application\TotpSecretVault;
use Erpify\Iam\Identity\Application\VerifySecondStep;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Infrastructure\Security\CrockfordRecoveryCodeAlgorithm;
use Erpify\Iam\Identity\Infrastructure\Security\Rfc6238TotpAlgorithm;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\ErrorContract\Domain\Exception\RateLimitExceeded;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\TotpFactorMother;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use Erpify\Tests\Unit\Shared\Persistence\Double\LockOrderJournal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The second step's one decision: nothing is evaluated without an enabled factor and a code; an accepted code is
 * spent; and every counted refusal — wrong, stale, malformed, out of window, or presented to a locked factor — does
 * the same work (one budget spend, one match, one count, one audit row), which is what keeps a refusal's kind out of
 * its cost. Two refusals are not counted: the owner's own accepted code repeated, and a code longer than any code.
 * The verdicts are counted on the real algorithm and the real envelope.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the real algorithm, envelope, factor and doubles the cases weave
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one test per verdict and per refusal the step distinguishes
 * @SuppressWarnings("PHPMD.TooManyMethods") those tests and the few arrangers they share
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
        $factor = 'stale' === $kind ? $this->enabledFactor($this->step()) : $this->enabledFactor();

        $this->assertSame(SecondStepVerdict::Refused, $this->verify($factor, $this->refusedCode($kind)));

        $this->assertRefusalWork($factor, 1);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideEveryRefusalDoesTheSameWorkCases(): iterable
    {
        yield 'a wrong code' => ['wrong'];
        yield 'a code of a step older than the last accepted one' => ['stale'];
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

    /**
     * The code of the step already accepted is its owner's code typed twice, not a guess: it is refused, recorded
     * with a row of its own, and counts toward neither the lock nor the cleared-failures notice.
     */
    #[Test]
    public function theCodeOfTheStepAlreadyAcceptedIsRefusedRecordedAndNotCounted(): void
    {
        $factor = $this->enabledFactor($this->step());

        $this->assertSame(SecondStepVerdict::Refused, $this->verify($factor, $this->codeAt($this->step())));

        $this->assertSame(0, $factor->failedCodeAttempts(), 'a replay was counted toward the lock');
        $this->assertSame(1, $this->totp->matches);
        $this->assertSame([UserMother::DEFAULT_ID], $this->budget->spentFor);
        $this->assertSame(['SECOND_FACTOR_CODE_REPLAYED'], \array_column($this->audit->records, 'action'));
        $this->assertSame([[]], \array_column($this->audit->records, 'metadata'), 'a replay row carries no code');
    }

    #[Test]
    public function aReplayOnALockedFactorIsNotCountedEither(): void
    {
        $factor = $this->enabledFactor($this->step());

        for ($refusal = 0; $refusal < TotpFactor::MAX_FAILED_CODES; ++$refusal) {
            $factor->recordRefusedCode(new DateTimeImmutable(self::NOW));
        }

        $this->assertSame(SecondStepVerdict::Refused, $this->verify($factor, $this->codeAt($this->step())));
        $this->assertSame(TotpFactor::MAX_FAILED_CODES, $factor->failedCodeAttempts());
    }

    #[Test]
    public function aCodeLongerThanAnyCodeIsRefusedWithNothingSpentOrCounted(): void
    {
        $factor = $this->enabledFactor();

        $this->assertSame(
            SecondStepVerdict::Refused,
            $this->verify($factor, \str_repeat('1', VerifySecondStep::MAX_CODE_LENGTH + 1)),
        );
        $this->assertNothingWasEvaluated();
        $this->assertSame(0, $factor->failedCodeAttempts());
    }

    #[Test]
    public function aCodeAtTheCeilingIsStillEvaluated(): void
    {
        $factor = $this->enabledFactor();

        $this->assertSame(
            SecondStepVerdict::Refused,
            $this->verify($factor, \str_repeat('1', VerifySecondStep::MAX_CODE_LENGTH)),
        );
        $this->assertSame(1, $factor->failedCodeAttempts());
    }

    #[Test]
    public function anIdentityGoneUnderTheLockIsUnavailableAndNothingIsEvaluated(): void
    {
        $users = new InMemoryUserRepository(UserMother::create());
        $users->goneUnderLock = true;

        $factor = $this->enabledFactor();

        $this->assertSame(SecondStepVerdict::Unavailable, $this->verify($factor, '123456', $users));
        $this->assertSame(
            SecondStepVerdict::Unavailable,
            $this->verifier($factor, $users)->verifyActive(UserMother::DEFAULT_ID, '123456'),
        );
        $this->assertNothingWasEvaluated();
        $this->assertSame(0, $factor->failedCodeAttempts());
    }

    /**
     * A re-proof does not wall a status — revoking a recovery secret is open to an identity in any — while a step
     * that opens a session refuses an identity no longer `ACTIVE` under the lock.
     */
    #[Test]
    public function onlyTheSessionOpeningStepWallsAnIdentityNoLongerActive(): void
    {
        $deactivated = UserMother::create();
        $deactivated->deactivate();

        $users = new InMemoryUserRepository($deactivated);

        $this->assertSame(
            SecondStepVerdict::Unavailable,
            $this->verifier($this->enabledFactor(), $users)->verifyActive(UserMother::DEFAULT_ID, '123456'),
        );
        $this->assertNothingWasEvaluated();

        $this->assertSame(
            SecondStepVerdict::Accepted,
            $this->verify($this->enabledFactor(), $this->codeAt($this->step()), $users),
        );
    }

    #[Test]
    public function theIdentityRowIsLockedBeforeTheFactorRow(): void
    {
        $journal = new LockOrderJournal();
        $users = new InMemoryUserRepository(UserMother::create());
        $users->lockOrderJournal = $journal;

        $factors = new InMemoryTotpFactorRepository($this->enabledFactor());
        $factors->lockOrderJournal = $journal;

        (new VerifySecondStep(
            $users,
            $factors,
            $this->totp,
            new CrockfordRecoveryCodeAlgorithm(),
            $this->vault,
            $this->budget,
            IdentityAudits::to($this->audit),
            new InlineTransactionManager(),
            FixedClock::at(self::NOW),
            new InMemoryOwedAdministratorAlertRepository(),
        ))->verify(UserMother::DEFAULT_ID, $this->wrongCode());

        $this->assertSame(
            [LockOrderJournal::IDENTITY_USER, LockOrderJournal::TOTP_FACTOR],
            $journal->crossTableOrder(),
        );
    }

    /**
     * Time is what an attacker has, so it resets nothing: a month later the count stands, the lock holds, and the next
     * refusal counts on top of the old ones.
     */
    #[Test]
    public function timeNeitherResetsTheCountNorLiftsTheLock(): void
    {
        $counting = $this->enabledFactor();
        $locked = $this->enabledFactor();

        for ($refusal = 0; $refusal < 4; ++$refusal) {
            $counting->recordRefusedCode(new DateTimeImmutable(self::NOW));
        }

        for ($refusal = 0; $refusal < TotpFactor::MAX_FAILED_CODES; ++$refusal) {
            $locked->recordRefusedCode(new DateTimeImmutable(self::NOW));
        }

        $this->assertSame(
            SecondStepVerdict::Missing,
            $this->aMonthLater($counting)->verify(UserMother::DEFAULT_ID, null),
        );
        $this->assertSame(4, $counting->failedCodeAttempts(), 'a month without a code reset the count');

        $this->assertSame(
            SecondStepVerdict::Refused,
            $this->aMonthLater($locked)->verify(UserMother::DEFAULT_ID, $this->wrongCode()),
        );
        $this->assertTrue($locked->isSecondStepLocked(), 'a month lifted the lock');
        $this->assertSame(TotpFactor::MAX_FAILED_CODES + 1, $locked->failedCodeAttempts());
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

    private function verify(
        ?TotpFactor $factor,
        ?string $code,
        ?InMemoryUserRepository $users = null,
    ): SecondStepVerdict {
        return $this->verifier($factor, $users)->verify(UserMother::DEFAULT_ID, $code);
    }

    private function verifier(?TotpFactor $factor, ?InMemoryUserRepository $users = null): VerifySecondStep
    {
        return new VerifySecondStep(
            $users ?? new InMemoryUserRepository(UserMother::create()),
            new InMemoryTotpFactorRepository(...($factor instanceof TotpFactor ? [$factor] : [])),
            $this->totp,
            new CrockfordRecoveryCodeAlgorithm(),
            $this->vault,
            $this->budget,
            IdentityAudits::to($this->audit),
            new InlineTransactionManager(),
            FixedClock::at(self::NOW),
            new InMemoryOwedAdministratorAlertRepository(),
        );
    }

    /**
     * A verifier reading a clock 31 days on, set as the ambient clock as well so the two never disagree.
     */
    private function aMonthLater(TotpFactor $factor): VerifySecondStep
    {
        $clock = new FixedClock((new DateTimeImmutable(self::NOW))->add(new DateInterval('P31D')));
        SystemClock::set($clock);

        return new VerifySecondStep(
            new InMemoryUserRepository(UserMother::create()),
            new InMemoryTotpFactorRepository($factor),
            $this->totp,
            new CrockfordRecoveryCodeAlgorithm(),
            $this->vault,
            $this->budget,
            IdentityAudits::to($this->audit),
            new InlineTransactionManager(),
            $clock,
            new InMemoryOwedAdministratorAlertRepository(),
        );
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
            'stale' => $this->codeAt($this->step() - 1),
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

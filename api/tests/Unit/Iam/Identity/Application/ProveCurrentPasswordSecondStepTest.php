<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Closure;
use DateTimeImmutable;
use Erpify\Iam\Identity\Application\ProveCurrentPassword;
use Erpify\Iam\Identity\Application\TotpSecretVault;
use Erpify\Iam\Identity\Application\VerifySecondStep;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Exception\InvalidCurrentPassword;
use Erpify\Iam\Identity\Domain\Exception\InvalidSecondFactorCode;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Infrastructure\Security\CrockfordRecoveryCodeAlgorithm;
use Erpify\Iam\Identity\Infrastructure\Security\Rfc6238TotpAlgorithm;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\TotpFactorMother;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The rule every route that re-proves a password inherits from this class (owner's decision of 2026-11-29): an
 * identity holding an enabled factor proves the code too, after the password and only after it, and a missing code
 * answers exactly like a refused one.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the real verifier, algorithm and envelope the cases run on
 */
#[CoversClass(ProveCurrentPassword::class)]
final class ProveCurrentPasswordSecondStepTest extends TestCase
{
    private const string NOW = '2041-03-07T10:15:20+00:00';

    private const string PASSWORD = 'the-current-password';

    private const string SECRET = 'twenty-bytes-secret!';

    private TotpSecretVault $vault;

    private RecordingSecondFactorCodeBudget $budget;

    private RecordingAuditLogger $audit;

    protected function setUp(): void
    {
        parent::setUp();
        SystemClock::set(FixedClock::at(self::NOW));
        $this->vault = SecondStepDoubles::vault();
        $this->budget = new RecordingSecondFactorCodeBudget();
        $this->audit = new RecordingAuditLogger();
    }

    #[Test]
    public function aCorrectPasswordAndAnAcceptedCodeProveTheSecondStep(): void
    {
        $factor = $this->enabledFactor();

        $secondStep = $this->proof($factor)->ensure($this->identity(), $this->correctPassword(), $this->currentCode());

        $this->assertTrue($secondStep->codeAccepted);
        $this->assertTrue($secondStep->concerns(UserMother::DEFAULT_ID));
        $this->assertSame($this->step(), $factor->lastAcceptedStep());
    }

    #[Test]
    public function aMissingCodeIsRefusedLikeAWrongOneAndCountsNothing(): void
    {
        $factor = $this->enabledFactor();

        try {
            $this->proof($factor)->ensure($this->identity(), $this->correctPassword());
            $this->fail('A missing code must be refused for an identity with an enabled factor.');
        } catch (InvalidSecondFactorCode) {
            $this->assertSame(0, $factor->failedCodeAttempts());
            $this->assertSame([], $this->budget->spentFor);
        }
    }

    #[Test]
    public function aRefusedCodeIsCountedAgainstTheFactor(): void
    {
        $factor = $this->enabledFactor();

        try {
            $this->proof($factor)->ensure($this->identity(), $this->correctPassword(), 'not-a-code');
            $this->fail('A refused code must be refused.');
        } catch (InvalidSecondFactorCode) {
            $this->assertSame(1, $factor->failedCodeAttempts());
            $this->assertSame(['SECOND_FACTOR_CODE_REFUSED'], \array_column($this->audit->records, 'action'));
        }
    }

    #[Test]
    public function aWrongPasswordNeverReachesTheCode(): void
    {
        $factor = $this->enabledFactor();
        $before = $factor->lastAcceptedStep();

        try {
            $this->proof($factor)->ensure(
                $this->identity(),
                static fn (HashedPassword $stored): bool => 'not-it' === $stored->toString(),
                $this->currentCode(),
            );
            $this->fail('A wrong password must be refused.');
        } catch (InvalidCurrentPassword) {
            $this->assertSame($before, $factor->lastAcceptedStep(), 'the right code was spent behind a wrong password');
            $this->assertSame([], $this->budget->spentFor);
            $this->assertSame(0, $factor->failedCodeAttempts());
        }
    }

    #[Test]
    public function anIdentityWithoutAFactorIsProvedByItsPasswordAlone(): void
    {
        $secondStep = $this->proof(null)->ensure($this->identity(), $this->correctPassword(), '123456');

        $this->assertFalse($secondStep->codeAccepted);
        $this->assertSame([], $this->budget->spentFor, 'a code nobody asked for is never evaluated');
    }

    private function proof(?TotpFactor $factor): ProveCurrentPassword
    {
        return new ProveCurrentPassword(new VerifySecondStep(
            new InMemoryUserRepository($this->identity()),
            new InMemoryTotpFactorRepository(...($factor instanceof TotpFactor ? [$factor] : [])),
            new Rfc6238TotpAlgorithm(),
            new CrockfordRecoveryCodeAlgorithm(),
            $this->vault,
            $this->budget,
            IdentityAudits::to($this->audit),
            new InlineTransactionManager(),
            FixedClock::at(self::NOW),
            new InMemoryOwedAdministratorAlertRepository(),
        ));
    }

    private function identity(): User
    {
        return UserMother::create(password: HashedPassword::fromHash(self::PASSWORD));
    }

    /**
     * @return Closure(HashedPassword): bool
     */
    private function correctPassword(): Closure
    {
        return static fn (HashedPassword $stored): bool => self::PASSWORD === $stored->toString();
    }

    private function enabledFactor(): TotpFactor
    {
        $factor = TotpFactorMother::pendingFor(
            sealedSecret: $this->vault->seal(TotpFactorMother::DEFAULT_SCOPE_ID, UserMother::DEFAULT_ID, self::SECRET),
        );
        $factor->enable($this->step() - 5, new DateTimeImmutable(self::NOW));

        return $factor;
    }

    private function currentCode(): string
    {
        return (new Rfc6238TotpAlgorithm())->codeAt(self::SECRET, $this->step());
    }

    private function step(): int
    {
        return \intdiv((new DateTimeImmutable(self::NOW))->getTimestamp(), Rfc6238TotpAlgorithm::PERIOD_SECONDS);
    }
}

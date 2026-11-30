<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Closure;
use DateTimeImmutable;
use Erpify\Iam\Identity\Application\GenerateRecoveryCodes;
use Erpify\Iam\Identity\Application\TotpSecretVault;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Exception\AccountDeactivated;
use Erpify\Iam\Identity\Domain\Exception\InvalidCurrentPassword;
use Erpify\Iam\Identity\Domain\Exception\InvalidSecondFactorCode;
use Erpify\Iam\Identity\Domain\Exception\SecondFactorNotEnrolled;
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
 * Issuing recovery codes: behind the password and then a code of the enabled factor; ten codes handed back once and
 * held as digests under the factor's secret, every earlier code retired; a factor enabled before codes existed served
 * like any other; a refused re-proof or an identity without an enabled factor issuing nothing.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the real verifier, algorithms, envelope and doubles
 */
#[CoversClass(GenerateRecoveryCodes::class)]
final class GenerateRecoveryCodesTest extends TestCase
{
    private const string NOW = '2041-03-07T10:15:20+00:00';

    private const string PASSWORD = 'the-current-password';

    private const string SECRET = 'twenty-bytes-secret!';

    private TotpSecretVault $vault;

    private RecordingAuditLogger $audit;

    protected function setUp(): void
    {
        parent::setUp();
        SystemClock::set(FixedClock::at(self::NOW));
        $this->vault = SecondStepDoubles::vault();
        $this->audit = new RecordingAuditLogger();
    }

    /**
     * The factor holds no code at the start, as one enabled before recovery codes existed does.
     */
    #[Test]
    public function aProvenIdentityGetsTenCodesHeldAsDigests(): void
    {
        $factor = $this->enabledFactor();

        $codes = $this->useCase($factor)->generate(UserMother::DEFAULT_ID, $this->password(true), $this->currentCode());

        $this->assertCount(10, \array_unique($codes));
        $this->assertSame(10, $factor->recoveryCodesRemaining());
        $this->assertSame(['SECOND_FACTOR_RECOVERY_CODES_GENERATED'], \array_column($this->audit->records, 'action'));
        $this->assertSame([[]], \array_column($this->audit->records, 'metadata'), 'the row carries no code');

        $digest = (new CrockfordRecoveryCodeAlgorithm())->digest(self::SECRET, $codes[9] ?? '');
        $this->assertIsString($digest);
        $this->assertTrue($factor->acceptRecoveryCode($digest, $this->now()));
    }

    #[Test]
    public function aNewIssueRetiresEveryEarlierCode(): void
    {
        $factor = $this->enabledFactor();
        $algorithm = new CrockfordRecoveryCodeAlgorithm();
        $earlier = $algorithm->issue(self::SECRET);
        $factor->replaceRecoveryCodes($earlier->digests, $this->now());

        // Proven by a code of the earlier issue, which the second step spends before the new issue replaces them all.
        $this->useCase($factor)->generate(UserMother::DEFAULT_ID, $this->password(true), $earlier->codes[0] ?? '');

        $digest = $algorithm->digest(self::SECRET, $earlier->codes[1] ?? '');
        $this->assertIsString($digest);
        $this->assertFalse($factor->acceptRecoveryCode($digest, $this->now()), 'regeneration invalidates every code');
        $this->assertSame(10, $factor->recoveryCodesRemaining());
    }

    #[Test]
    public function aWrongPasswordIssuesNothing(): void
    {
        $factor = $this->enabledFactor();

        try {
            $this->useCase($factor)->generate(UserMother::DEFAULT_ID, $this->password(false), $this->currentCode());
            $this->fail('A wrong password must be refused.');
        } catch (InvalidCurrentPassword) {
            $this->assertSame(0, $factor->recoveryCodesRemaining());
            $this->assertSame([], $this->audit->records);
        }
    }

    #[Test]
    public function aMissingCodeIssuesNothing(): void
    {
        $factor = $this->enabledFactor();

        try {
            $this->useCase($factor)->generate(UserMother::DEFAULT_ID, $this->password(true));
            $this->fail('A missing code must be refused for an enabled factor.');
        } catch (InvalidSecondFactorCode) {
            $this->assertSame(0, $factor->recoveryCodesRemaining());
        }
    }

    #[Test]
    public function aPendingFactorHasNoCodesToIssue(): void
    {
        $this->expectException(SecondFactorNotEnrolled::class);

        $this->useCase(TotpFactorMother::pendingFor())->generate(UserMother::DEFAULT_ID, $this->password(true));
    }

    #[Test]
    public function anIdentityThatIsNotActiveIsWalledBeforeAnythingIsProved(): void
    {
        $this->expectException(AccountDeactivated::class);

        $this->useCase($this->enabledFactor(), UserMother::invited())
            ->generate(UserMother::DEFAULT_ID, $this->password(true), $this->currentCode());
    }

    private function useCase(TotpFactor $factor, ?User $identity = null): GenerateRecoveryCodes
    {
        $factors = new InMemoryTotpFactorRepository($factor);
        $identity ??= UserMother::create(password: HashedPassword::fromHash(self::PASSWORD));

        return new GenerateRecoveryCodes(
            new InMemoryUserRepository($identity),
            $factors,
            SecondStepDoubles::proveCurrentPassword($factors, $this->vault),
            new CrockfordRecoveryCodeAlgorithm(),
            $this->vault,
            $this->audit,
            new InlineTransactionManager(),
            FixedClock::at(self::NOW),
        );
    }

    private function enabledFactor(): TotpFactor
    {
        $factor = TotpFactorMother::pendingFor(
            sealedSecret: $this->vault->seal(TotpFactorMother::DEFAULT_SCOPE_ID, UserMother::DEFAULT_ID, self::SECRET),
        );
        $factor->enable($this->step() - 5, $this->now());

        return $factor;
    }

    /**
     * @return Closure(HashedPassword): bool
     */
    private function password(bool $correct): Closure
    {
        return static fn (HashedPassword $stored): bool => $correct && self::PASSWORD === $stored->toString();
    }

    private function currentCode(): string
    {
        return (new Rfc6238TotpAlgorithm())->codeAt(self::SECRET, $this->step());
    }

    private function step(): int
    {
        return \intdiv($this->now()->getTimestamp(), Rfc6238TotpAlgorithm::PERIOD_SECONDS);
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::NOW);
    }
}

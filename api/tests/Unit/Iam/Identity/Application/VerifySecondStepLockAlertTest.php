<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use DateTimeImmutable;
use Erpify\Iam\Identity\Application\SecondStepVerdict;
use Erpify\Iam\Identity\Application\TotpSecretVault;
use Erpify\Iam\Identity\Application\VerifySecondStep;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Domain\Enum\AdministratorAlertKind;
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
 * The refusal that locks a second step owes the other administrators their alert, in its own unit of work, so the
 * obligation outlives whatever later happens to the factor's row — a recovery code lifting the lock, a disable, a
 * reset. Only the locking refusal owes one, whatever the identity's roles: whether it holds `ADMIN` is read when the
 * alert is delivered.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the real algorithms and envelope, the factor and the doubles
 */
#[CoversClass(VerifySecondStep::class)]
final class VerifySecondStepLockAlertTest extends TestCase
{
    private const string NOW = '2041-03-07T10:15:20+00:00';

    private const string SECRET = 'twenty-bytes-secret!';

    private TotpSecretVault $vault;

    private InlineTransactionManager $transactions;

    private InMemoryOwedAdministratorAlertRepository $alerts;

    protected function setUp(): void
    {
        parent::setUp();
        SystemClock::set(FixedClock::at(self::NOW));
        $this->vault = SecondStepDoubles::vault();
        $this->transactions = new InlineTransactionManager();
        $this->alerts = new InMemoryOwedAdministratorAlertRepository();
        $this->alerts->transactionWitness = $this->transactions;
    }

    #[Test]
    public function theRefusalThatLocksOwesTheAlertOnceAndInsideItsUnit(): void
    {
        $factor = $this->enabledFactor();

        for ($refusal = 1; $refusal < TotpFactor::MAX_FAILED_CODES; ++$refusal) {
            $factor->recordRefusedCode(new DateTimeImmutable(self::NOW));
        }

        $this->assertSame(SecondStepVerdict::Refused, $this->verify($factor));
        $this->assertTrue($factor->isSecondStepLocked());
        $this->assertSame(SecondStepVerdict::Refused, $this->verify($factor), 'a locked factor refuses again');

        $this->assertSame(
            [AdministratorAlertKind::SecondStepLock],
            $this->alerts->kindsOwedAbout(UserMother::DEFAULT_ID),
            'owed once, by the refusal that locked',
        );
        $this->assertSame([true], $this->alerts->owedInside);
    }

    #[Test]
    public function aRefusalThatDoesNotLockOwesNoAlert(): void
    {
        $this->verify($this->enabledFactor());

        $this->assertSame([], $this->alerts->all());
    }

    private function verify(TotpFactor $factor): SecondStepVerdict
    {
        return (new VerifySecondStep(
            new InMemoryUserRepository(UserMother::create()),
            new InMemoryTotpFactorRepository($factor),
            new Rfc6238TotpAlgorithm(),
            new CrockfordRecoveryCodeAlgorithm(),
            $this->vault,
            new RecordingSecondFactorCodeBudget(),
            IdentityAudits::to(new RecordingAuditLogger()),
            $this->transactions,
            FixedClock::at(self::NOW),
            $this->alerts,
        ))->verify(UserMother::DEFAULT_ID, $this->codeOutsideTheWindow());
    }

    private function enabledFactor(): TotpFactor
    {
        $factor = TotpFactorMother::pendingFor(
            sealedSecret: $this->vault->seal(TotpFactorMother::DEFAULT_SCOPE_ID, UserMother::DEFAULT_ID, self::SECRET),
        );
        $factor->enable($this->step() - 5, new DateTimeImmutable(self::NOW));

        return $factor;
    }

    /** The code three steps ahead: never in the window the step accepts, so always a counted refusal. */
    private function codeOutsideTheWindow(): string
    {
        return (new Rfc6238TotpAlgorithm())->codeAt(self::SECRET, $this->step() + 3);
    }

    private function step(): int
    {
        return \intdiv((new DateTimeImmutable(self::NOW))->getTimestamp(), Rfc6238TotpAlgorithm::PERIOD_SECONDS);
    }
}

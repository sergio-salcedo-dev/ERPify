<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Application\SecondStepVerdict;
use Erpify\Iam\Identity\Application\TotpSecretVault;
use Erpify\Iam\Identity\Application\VerifySecondStep;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Domain\Repository\OwedAdministratorAlertRepository;
use Erpify\Iam\Identity\Domain\Repository\TotpFactorRepository;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Identity\Infrastructure\Security\CrockfordRecoveryCodeAlgorithm;
use Erpify\Iam\Identity\Infrastructure\Security\Rfc6238TotpAlgorithm;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Unit\Iam\Identity\Application\IdentityAudits;
use Erpify\Tests\Unit\Iam\Identity\Application\RecordingSecondFactorCodeBudget;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A recovery code is spent once, against real Postgres and the real adapters: while the second step decides on a
 * recovery code it holds the factor's row, so a second connection asking for that row is refused rather than let in to
 * spend the same code, and once the first commits the code is gone, so the second presentation is refused. Two
 * requests cannot race inside one PHPUnit process, so the race is asked as a contender meets it, from a second
 * connection with `NOWAIT`, in the way {@see RecoverySecretLockOrderFunctionalTest} asks its lock order.
 *
 * The code budget and the audit logger are doubled: neither decides the spend, and real ones would leave a limiter
 * bucket and `security` rows behind in a database other tests read.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the real verifier's collaborators, from the container
 */
#[CoversClass(VerifySecondStep::class)]
final class RecoveryCodeSpendLockFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;
    use SeatsAnEnabledSecondFactor;

    private string $userId = '';

    private ?Connection $outside = null;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();

        $this->userId = Uuid::generate();

        $user = User::register(
            $this->userId,
            \sprintf('recovery-spend-%s@erpify.test', \str_replace('-', '', $this->userId)),
            HashedPassword::fromHash('$2y$04$abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ012'),
            Role::AUDIT_READER,
        );
        $user->pullDomainEvents();

        $entityManager = $this->service(EntityManagerInterface::class);
        $entityManager->persist($user);
        $entityManager->flush();
        $entityManager->clear();
    }

    protected function tearDown(): void
    {
        $this->outside?->close();
        $this->outside = null;

        $this->forgetFactorOf($this->userId);
        $this->service(Connection::class)->executeStatement(
            'DELETE FROM identity_user WHERE id = CAST(:id AS uuid)',
            ['id' => $this->userId],
        );

        parent::tearDown();
    }

    #[Test]
    public function theFactorRowIsHeldWhileARecoveryCodeIsSpentAndTheSecondPresentationIsRefused(): void
    {
        $this->seatEnabledFactor($this->userId);
        $codes = $this->seatRecoveryCodes($this->userId);
        $factorId = $this->factorIdOf($this->userId);

        $heldWhileDeciding = [];
        $verifier = $this->verifier(function () use ($factorId, &$heldWhileDeciding): void {
            $heldWhileDeciding[] = $this->isLockedFromOutside($factorId);
        });

        $this->assertSame(SecondStepVerdict::Accepted, $verifier->verify($this->userId, $codes[0] ?? ''));
        $this->assertSame([true], $heldWhileDeciding, 'a contender could read the row while the code was spent');
        $this->assertSame(9, $this->recoveryCodesHeldBy($this->userId), 'the spend did not commit');

        $this->assertSame(SecondStepVerdict::Refused, $verifier->verify($this->userId, $codes[0] ?? ''));
        $this->assertSame(1, $this->failedCodeAttemptsOf($this->userId), 'a spent code is refused and counted');
    }

    /**
     * @param callable(): void $afterLock
     */
    private function verifier(callable $afterLock): VerifySecondStep
    {
        return new VerifySecondStep(
            $this->service(UserRepository::class),
            new ProbingTotpFactorRepository($this->service(TotpFactorRepository::class), $afterLock(...)),
            new Rfc6238TotpAlgorithm(),
            new CrockfordRecoveryCodeAlgorithm(),
            $this->service(TotpSecretVault::class),
            new RecordingSecondFactorCodeBudget(),
            IdentityAudits::to(new RecordingAuditLogger()),
            $this->service(TransactionManager::class),
            $this->service(Clock::class),
            $this->service(OwedAdministratorAlertRepository::class),
        );
    }

    private function factorIdOf(string $userId): string
    {
        $id = $this->service(Connection::class)->fetchOne(
            'SELECT id FROM identity_totp_factor WHERE user_id = CAST(:id AS uuid)',
            ['id' => $userId],
        );
        $this->assertIsString($id);

        return $id;
    }

    private function isLockedFromOutside(string $factorId): bool
    {
        $probe = $this->outside ??= DriverManager::getConnection($this->service(Connection::class)->getParams());
        $probe->beginTransaction();

        try {
            $probe->fetchOne(
                'SELECT id FROM identity_totp_factor WHERE id = CAST(:id AS uuid) FOR UPDATE NOWAIT',
                ['id' => $factorId],
            );

            return false;
        } catch (DriverException $driverException) {
            $this->assertSame('55P03', $driverException->getSQLState(), 'the probe failed for another reason');

            return true;
        } finally {
            if ($probe->isTransactionActive()) {
                $probe->rollBack();
            }
        }
    }
}

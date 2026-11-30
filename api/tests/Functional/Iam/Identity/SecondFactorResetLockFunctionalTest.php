<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Application\ResetSecondFactor;
use Erpify\Iam\Identity\Application\SendSecondStepNoticeEmailBestEffort;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Domain\Repository\AdministratorAddressBook;
use Erpify\Iam\Identity\Domain\Repository\TotpFactorRepository;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Session\Application\RevokeAllSessions;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Audit\Application\ActorContextFactory;
use Erpify\Shared\Crypto\Application\Keystore;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The reset's lock order, against real Postgres and the real adapters: while it decides on the factor it holds BOTH
 * the identity's row and the factor's, so a second step, a disable or a recovery-code issue arriving for the same
 * identity — each takes the same two rows in the same order — waits behind it rather than deciding on a factor the
 * reset is about to delete. Two requests cannot race inside one PHPUnit process, so the claim is asked as a contender
 * meets it, from a second connection with `NOWAIT`, the shape of {@see RecoveryCodeSpendLockFunctionalTest}.
 *
 * The audit logger is doubled: it decides nothing here, and a real one would leave `security` rows behind.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the real reset's collaborators, from the container
 */
#[CoversClass(ResetSecondFactor::class)]
final class SecondFactorResetLockFunctionalTest extends KernelTestCase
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
            \sprintf('reset-lock-%s@erpify.test', \str_replace('-', '', $this->userId)),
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
    public function theIdentityRowAndTheFactorRowAreBothHeldWhileTheResetDecides(): void
    {
        $this->seatEnabledFactor($this->userId);

        $held = [];
        $this->reset(function () use (&$held): void {
            $held = [
                'identity' => $this->isLockedFromOutside('identity_user', 'id'),
                'factor' => $this->isLockedFromOutside('identity_totp_factor', 'user_id'),
            ];
        })->run($this->userId);

        $this->assertSame(['identity' => true, 'factor' => true], $held, 'a contender could read a row being reset');
        $this->assertFalse(
            $this->service(TotpFactorRepository::class)->hasEnabledFactor($this->userId),
            'the reset did not commit',
        );
    }

    /**
     * @param callable(): void $afterFactorLock
     */
    private function reset(callable $afterFactorLock): ResetSecondFactor
    {
        return new ResetSecondFactor(
            $this->service(UserRepository::class),
            new ProbingTotpFactorRepository($this->service(TotpFactorRepository::class), $afterFactorLock(...)),
            $this->service(Keystore::class),
            $this->service(RevokeAllSessions::class),
            new RecordingAuditLogger(),
            $this->service(ActorContextFactory::class),
            $this->service(AdministratorAddressBook::class),
            $this->service(SendSecondStepNoticeEmailBestEffort::class),
            $this->service(TransactionManager::class),
        );
    }

    private function isLockedFromOutside(string $table, string $column): bool
    {
        $probe = $this->outside ??= DriverManager::getConnection($this->service(Connection::class)->getParams());
        $probe->beginTransaction();

        try {
            $probe->fetchOne(
                \sprintf('SELECT 1 FROM %s WHERE %s = CAST(:id AS uuid) FOR UPDATE NOWAIT', $table, $column),
                ['id' => $this->userId],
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

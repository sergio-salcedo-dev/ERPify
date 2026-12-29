<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use DateInterval;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Application\AccountActPolicy;
use Erpify\Iam\Identity\Application\ResetSecondFactor;
use Erpify\Iam\Identity\Application\SendSecondStepNoticeEmailBestEffort;
use Erpify\Iam\Identity\Application\TotpSecretVault;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Domain\Repository\OwedAdministratorAlertRepository;
use Erpify\Iam\Identity\Domain\Repository\TotpFactorRepository;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Session\Application\RevokeAllSessions;
use Erpify\Iam\Session\Domain\Entity\Session;
use Erpify\Iam\Session\Domain\Repository\SessionRepository;
use Erpify\Iam\Session\Domain\SessionId;
use Erpify\Organization\Membership\Application\FindMembershipStanding;
use Erpify\Shared\Audit\Application\ActorContextFactory;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Crypto\Application\Keystore;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Database\OwnerConnection;
use Erpify\Tests\Unit\Iam\Identity\Application\IdentityAudits;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\FailingAuditLogger;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The reset's lock order, against real Postgres and the real adapters: while it decides on the factor it holds BOTH
 * the identity's row and the factor's, so a second step, a disable or a recovery-code issue arriving for the same
 * identity — each takes the same two rows in the same order — waits behind it rather than deciding on a factor the
 * reset is about to delete. Two requests cannot race inside one PHPUnit process, so the claim is asked as a contender
 * meets it, from a second connection with `NOWAIT`, the shape of {@see RecoveryCodeSpendLockFunctionalTest}.
 *
 * The audit logger is doubled: it decides nothing here, and a real one would leave `security` rows behind. Doubled to
 * throw, it is also how the second case makes the reset's LAST write fail, to show that everything before it — the
 * factor row, its key, the sessions and the event the revocation appended — rolls back with it on Postgres.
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

    private string $scope = '';

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();

        $this->userId = Uuid::generate();

        $user = User::register(
            $this->userId,
            \sprintf('reset-lock-%s@erpify.test', \str_replace('-', '', $this->userId)),
            HashedPassword::fromHash('$2y$04$abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ012'),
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

        $connection = $this->service(Connection::class);
        OwnerConnection::beside($connection)->executeStatement(
            'DELETE FROM iam_session WHERE user_id = CAST(:id AS uuid)',
            ['id' => $this->userId],
        );
        OwnerConnection::beside($connection)->executeStatement(
            'DELETE FROM event_store WHERE aggregate_id = CAST(:id AS uuid)',
            ['id' => $this->userId],
        );
        $connection->executeStatement('DELETE FROM dek_keystore WHERE encryption_scope_id = :scope', [
            'scope' => $this->scope,
        ]);
        $this->forgetFactorOf($this->userId);
        $connection->executeStatement(
            'DELETE FROM identity_user WHERE id = CAST(:id AS uuid)',
            ['id' => $this->userId],
        );

        parent::tearDown();
    }

    #[Test]
    public function theIdentityRowAndTheFactorRowAreBothHeldWhileTheResetDecides(): void
    {
        $this->seat();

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
     * The audit row is the reset's last write: failing it must take the factor's deletion, the key's tombstone, the
     * sessions' revocation and the revocation's event back with it, so nothing is left half reset.
     */
    #[Test]
    public function theWholeResetRollsBackWhenItsLastWriteFails(): void
    {
        $this->seat();
        $this->seatSession();

        // Nothing to probe under the lock here: this case fails the reset's last write instead.
        $probeNothing = static function (): void {
        };

        try {
            $this->reset($probeNothing, new FailingAuditLogger())->run($this->userId);
            $this->fail('The failing audit write must surface.');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame('audit write failed', $runtimeException->getMessage());
        }

        $connection = $this->service(Connection::class);
        $this->assertTrue(
            $this->service(TotpFactorRepository::class)->hasEnabledFactor($this->userId),
            'the factor row came back',
        );
        $this->assertSame(0, $this->rowCount(
            'SELECT count(*) FROM dek_keystore WHERE encryption_scope_id = :id AND destroyed_at IS NOT NULL',
            $this->scope,
        ), 'the key is live again');
        $this->assertSame(1, $this->rowCount(
            "SELECT count(*) FROM iam_session WHERE user_id = CAST(:id AS uuid) AND status = 'ACTIVE'",
            $this->userId,
        ), 'the session is live again');
        $this->assertSame(0, $this->rowCount(
            'SELECT count(*) FROM event_store WHERE aggregate_id = CAST(:id AS uuid)',
            $this->userId,
        ), 'the revocation event rolled back too');
        $this->assertFalse($connection->isTransactionActive(), 'no transaction is left open');
    }

    /**
     * @param callable(): void $afterFactorLock
     */
    private function reset(callable $afterFactorLock, ?AuditLogger $audit = null): ResetSecondFactor
    {
        return new ResetSecondFactor(
            $this->service(UserRepository::class),
            new ProbingTotpFactorRepository($this->service(TotpFactorRepository::class), $afterFactorLock(...)),
            $this->service(Keystore::class),
            $this->service(RevokeAllSessions::class),
            IdentityAudits::to($audit ?? new RecordingAuditLogger()),
            $this->service(ActorContextFactory::class),
            $this->service(OwedAdministratorAlertRepository::class),
            $this->service(SendSecondStepNoticeEmailBestEffort::class),
            $this->service(AccountActPolicy::class),
            $this->service(FindMembershipStanding::class),
            $this->service(TransactionManager::class),
        );
    }

    private function seat(): void
    {
        $this->seatEnabledFactor($this->userId);

        $scopeId = $this->service(Connection::class)->fetchOne(
            'SELECT scope_id FROM identity_totp_factor WHERE user_id = CAST(:id AS uuid)',
            ['id' => $this->userId],
        );
        $this->assertIsString($scopeId);
        $this->scope = TotpSecretVault::scopeOf($scopeId)->toString();
    }

    private function seatSession(): void
    {
        $session = Session::start(
            SessionId::generate()->toString(),
            $this->userId,
            '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50',
            'Reset rollback device',
            '127.0.0.1',
            $this->service(Clock::class)->now()->add(new DateInterval('P1D')),
        );
        $session->pullDomainEvents();
        $this->service(SessionRepository::class)->save($session);
    }

    private function rowCount(string $sql, string $id): int
    {
        $count = OwnerConnection::beside($this->service(Connection::class))->fetchOne($sql, ['id' => $id]);
        $this->assertIsNumeric($count);

        return (int) $count;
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

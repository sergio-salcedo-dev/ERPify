<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Domain\Exception\RemovalTimedOut;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DbalTimeBoundTransaction;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use LogicException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @internal
 */
#[CoversClass(DbalTimeBoundTransaction::class)]
#[CoversClass(RemovalTimedOut::class)]
final class DbalTimeBoundTransactionTest extends KernelTestCase
{
    use ResolvesContainerServices;
    use SeatsAnOrganization;

    private Connection $connection;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = $this->service(Connection::class);
    }

    #[Test]
    public function itGivesUpWaitingForALock(): void
    {
        $organizationId = $this->seatOrganization();
        $holder = OwnerConnection::openBeside($this->connection);
        $holder->beginTransaction();
        $lock = 'SELECT id FROM organization WHERE id = ? FOR UPDATE';
        $holder->fetchOne($lock, [$organizationId]);

        try {
            $this->expectException(RemovalTimedOut::class);
            $this->bound(lock: 50)->run(fn (): mixed => $this->connection->fetchOne($lock, [$organizationId]));
        } finally {
            $holder->rollBack();
            $holder->close();
        }
    }

    #[Test]
    public function itGivesUpOnAStatementWhoeverWrappedWhatItRaised(): void
    {
        $this->expectException(RemovalTimedOut::class);

        $this->bound(statement: 50)->run(function (): void {
            try {
                $this->connection->fetchOne('SELECT pg_sleep(5)');
            } catch (\Doctrine\DBAL\Exception $exception) {
                throw new RuntimeException('wrapped', previous: $exception);
            }
        });
    }

    #[Test]
    public function theBoundsEndWithTheTransactionAndTheAnswerIsTheWorks(): void
    {
        $bounds = "SELECT current_setting('lock_timeout') || ' ' || current_setting('statement_timeout')";
        $before = $this->connection->fetchOne($bounds);

        $this->assertSame('70ms 80ms', $this->bound(70, 80)->run(fn (): mixed => $this->connection->fetchOne($bounds)));
        $this->assertSame($before, $this->connection->fetchOne($bounds));
    }

    #[Test]
    public function whatIsNoTimeoutIsRaisedAsItWas(): void
    {
        $fault = new LogicException('not a timeout');

        $this->expectExceptionObject($fault);

        $this->bound()->run(static fn (): never => throw $fault);
    }

    private function bound(int $lock = 5_000, int $statement = 5_000): DbalTimeBoundTransaction
    {
        return new DbalTimeBoundTransaction(
            $this->connection,
            $this->service(TransactionManager::class),
            $lock,
            $statement,
        );
    }
}

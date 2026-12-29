<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Event;

use Doctrine\DBAL\Connection;
use Erpify\Shared\Event\Infrastructure\Persistence\DbalEventLogBound;
use Erpify\Tests\Functional\ResolvesContainerServices;
use LogicException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What the bound of the log rests on, and is refused or red without.
 *
 * @internal
 */
#[CoversClass(DbalEventLogBound::class)]
final class EventLogBoundConditionsFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;

    private Connection $connection;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = $this->service(Connection::class);
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        parent::tearDown();
    }

    /** The page would be read on the snapshot of the first statement, older than the floors. */
    #[Test]
    public function aPageIsNotReadOnAnOldSnapshot(): void
    {
        $this->connection->beginTransaction();
        $this->connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');

        $this->expectExceptionObject(new LogicException('The event log is projected under READ COMMITTED alone.'));

        (new DbalEventLogBound($this->connection))->read();
    }

    #[Test]
    public function aFloorIsRefusedOutsideATransaction(): void
    {
        $this->expectException(LogicException::class);

        (new DbalEventLogBound($this->connection))->holdFloor();
    }

    /** A session that kept a reserve of numbers would insert below the floor it holds. */
    #[Test]
    public function theSequenceGivesOutItsNumbersOneByOne(): void
    {
        $this->assertSame([1, 1], $this->connection->fetchNumeric(
            "SELECT seqcache, seqincrement FROM pg_sequence WHERE seqrelid = 'event_store_sequence_seq'::regclass",
        ));
    }
}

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

    /** Read the other way round, a floor taken and an event numbered between the two would be missed. */
    #[Test]
    public function theFloorsAreLookedForAfterTheLastNumberIsRead(): void
    {
        $statements = [];
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAssociative')->willReturnCallback(
            static function (string $sql) use (&$statements): array {
                $statements[] = $sql;

                return ['last' => 0, 'lowest' => null, 'isolation' => 'read committed'];
            },
        );
        (new DbalEventLogBound($connection))->read();
        $this->assertCount(1, $statements);

        $plan = \implode("\n", \array_map(
            static fn (mixed $line): string => \is_scalar($line) ? (string) $line : '',
            $this->connection->fetchFirstColumn(
                'EXPLAIN (VERBOSE, COSTS OFF) ' . $statements[0],
                ['class' => 1163284301],
            ),
        ));

        $this->assertMatchesRegularExpression(
            '/^Nested Loop.*\n  ->  Result\n\s+Output: COALESCE\(pg_sequence_last_value.*->  Aggregate\n'
            . '\s+Output: min\(LEAST\([^\n]*pg_sequence_last_value.*'
            . '->  Function Scan on pg_catalog\.pg_lock_status/s',
            $plan,
            'the scan of the locks is the inner side, under an aggregate that needs the number the outer one reads',
        );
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

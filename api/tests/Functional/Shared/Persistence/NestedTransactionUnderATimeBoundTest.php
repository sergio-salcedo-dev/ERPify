<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Persistence;

use Doctrine\DBAL\Connection;
use Erpify\Shared\Persistence\Application\TimeBound;
use Erpify\Shared\Persistence\Application\TimeBoundTransaction;
use Erpify\Shared\Persistence\Application\TimeRanOut;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Persistence\Infrastructure\TimeBound\StatementDeadlineConnection;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The level of a nested transaction is counted before its savepoint is sent, so a refusal there leaves it open.
 *
 * @internal
 */
#[CoversClass(StatementDeadlineConnection::class)]
final class NestedTransactionUnderATimeBoundTest extends KernelTestCase
{
    use ResolvesContainerServices;

    private Connection $connection;

    private TimeBoundTransaction $transaction;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = $this->service(Connection::class);
        $this->transaction = $this->service(TimeBoundTransaction::class);
    }

    #[DataProvider('provideATimeThatEndsAroundANestedTransactionLeavesNoneOpenCases')]
    #[Test]
    public function aTimeThatEndsAroundANestedTransactionLeavesNoneOpen(int $before, int $inside): void
    {
        $nested = $this->service(TransactionManager::class);

        try {
            $this->transaction->run(new TimeBound(5_000, null, 100), function () use ($nested, $before, $inside): void {
                \usleep($before);
                $nested->transactional(static function () use ($inside): void {
                    \usleep($inside);
                });
                $this->connection->fetchOne('SELECT 1');
            });
            $this->fail('It went on after the end.');
        } catch (TimeRanOut) {
            $this->assertSame(0, $this->connection->getTransactionNestingLevel());
        } finally {
            $this->connection->close();
        }
    }

    /**
     * @return iterable<string, array{int, int}> the microseconds that go by before it and inside it
     */
    public static function provideATimeThatEndsAroundANestedTransactionLeavesNoneOpenCases(): iterable
    {
        yield 'before it begins' => [150_000, 0];
        yield 'before it is released' => [0, 150_000];
    }
}

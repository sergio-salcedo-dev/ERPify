<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Erpify\Shared\Persistence\Application\TimeBound;
use Erpify\Shared\Persistence\Application\TimeBoundTransaction;
use Erpify\Shared\Persistence\Application\TimeRanOut;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Persistence\Infrastructure\TimeBound\DbalTimeBoundTransaction;
use Erpify\Shared\Persistence\Infrastructure\TimeBound\StatementDeadline;
use Erpify\Shared\Persistence\Infrastructure\TimeBound\StatementDeadlineConnection;
use Erpify\Shared\Persistence\Infrastructure\TimeBound\StatementDeadlineDriver;
use Erpify\Shared\Persistence\Infrastructure\TimeBound\StatementDeadlineMiddleware;
use Erpify\Shared\Persistence\Infrastructure\TimeBound\StatementDeadlineStatement;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use InvalidArgumentException;
use LogicException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @internal
 */
#[CoversClass(DbalTimeBoundTransaction::class)]
#[CoversClass(StatementDeadline::class)]
#[CoversClass(StatementDeadlineConnection::class)]
#[CoversClass(StatementDeadlineMiddleware::class)]
#[CoversClass(StatementDeadlineDriver::class)]
#[CoversClass(StatementDeadlineStatement::class)]
#[CoversClass(TimeBound::class)]
#[CoversClass(TimeRanOut::class)]
final class DbalTimeBoundTransactionTest extends KernelTestCase
{
    use ResolvesContainerServices;
    use SeatsAnOrganization;

    private const string BOUNDS = "SELECT current_setting('lock_timeout') || ' ' "
        . "|| current_setting('statement_timeout')";

    private Connection $connection;

    private TimeBoundTransaction $transaction;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = $this->service(Connection::class);
        $this->transaction = $this->service(TimeBoundTransaction::class);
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
            $this->expectException(TimeRanOut::class);
            $this->transaction->run(
                new TimeBound(50),
                fn (): mixed => $this->connection->fetchOne($lock, [$organizationId]),
            );
        } finally {
            $holder->rollBack();
            $holder->close();
        }
    }

    #[Test]
    public function itGivesUpOnAStatementWhoeverWrappedWhatItRaised(): void
    {
        $this->expectException(TimeRanOut::class);

        $this->transaction->run(new TimeBound(5_000, 50), function (): void {
            try {
                $this->connection->fetchOne('SELECT pg_sleep(5)');
            } catch (Exception $exception) {
                throw new RuntimeException('wrapped', previous: $exception);
            }
        });
    }

    /** No statement goes past its own bound, and together they would go far past the whole's. */
    #[Test]
    public function theWholeEndsInTimeHoweverManyStatementsItIs(): void
    {
        $startedAt = \hrtime(true);

        try {
            $this->transaction->run(new TimeBound(5_000, 1_000, 500), function (): void {
                for ($i = 0; $i < 30; ++$i) {
                    $this->connection->fetchOne('SELECT pg_sleep(?)', ['0.2']);
                }
            });
            $this->fail('Thirty fifths of a second went by.');
        } catch (TimeRanOut) {
            $this->assertLessThan(2_000, (\hrtime(true) - $startedAt) / 1_000_000);
        }
    }

    /** Once nothing is left a statement is not sent, whichever way it would be. */
    #[Test]
    public function nothingIsSentOnceTheTimeIsOver(): void
    {
        $statements = [
            fn (): mixed => $this->connection->fetchOne('SELECT 1'),
            fn (): mixed => $this->connection->executeStatement('SELECT 1'),
            fn (): mixed => $this->connection->fetchOne('SELECT CAST(? AS INT)', [1]),
        ];

        foreach ($statements as $statement) {
            try {
                $this->transaction->run(new TimeBound(50, null, 1), static function () use ($statement): void {
                    \usleep(2_000);
                    $statement();
                });
                $this->fail('A statement was sent after the end.');
            } catch (TimeRanOut $timeRanOut) {
                $this->assertInstanceOf(TimeRanOut::class, $timeRanOut->getPrevious());
            }
        }
    }

    /** Whoever asked has been told that nothing changed, so what was written in time is undone too. */
    #[Test]
    public function nothingIsCommittedOnceTheTimeIsOver(): void
    {
        $organizationId = $this->seatOrganization();
        $name = fn (): mixed => OwnerConnection::beside($this->connection)
            ->fetchOne('SELECT name FROM organization WHERE id = ?', [$organizationId])
        ;
        $before = $name();

        try {
            $this->transaction->run(new TimeBound(5_000, null, 500), function () use ($organizationId): void {
                $this->connection->executeStatement(
                    'UPDATE organization SET name = ? WHERE id = ?',
                    ['Too late', $organizationId],
                );
                \usleep(600_000);
            });
            $this->fail('It was committed after the end.');
        } catch (TimeRanOut) {
            $this->assertSame($before, $name());
        }

        $this->assertFalse($this->connection->isTransactionActive());
        $this->assertSame(1, $this->transaction->run(
            new TimeBound(5_000),
            fn (): mixed => $this->connection->fetchOne('SELECT 1'),
        ));
        OwnerConnection::beside($this->connection)->executeStatement(
            "SET lock_timeout = '1s'; UPDATE organization SET name = name WHERE id = '" . $organizationId . "'",
        );
    }

    #[Test]
    public function theBoundsEndWithTheTransactionAndTheAnswerIsTheWorks(): void
    {
        $before = $this->connection->fetchOne(self::BOUNDS);

        $this->assertSame('70ms 80ms', $this->boundsUnder(new TimeBound(70, 80)));
        $this->assertSame('70ms 0', $this->boundsUnder(new TimeBound(70)));
        $this->assertSame($before, $this->connection->fetchOne(self::BOUNDS));
    }

    /** PostgreSQL undoes a setting with the savepoint it was sent under. */
    #[Test]
    public function aNestedFailureLeavesTheBoundsStanding(): void
    {
        $bounds = $this->transaction->run(new TimeBound(70, 80), function (): mixed {
            try {
                $this->connection->transactional(function (): never {
                    $this->connection->executeStatement('SELECT 1');

                    throw new RuntimeException('inside');
                });
            } catch (RuntimeException) {
                return $this->connection->fetchOne(self::BOUNDS);
            }
        });

        $this->assertSame('70ms 80ms', $bounds);
    }

    /** The level of a nested transaction is counted before its savepoint is sent, so a refusal there leaves it open. */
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

    #[Test]
    public function whatIsNoTimeoutIsRaisedAsItWas(): void
    {
        $fault = new LogicException('not a timeout');

        $this->expectExceptionObject($fault);

        $this->transaction->run(new TimeBound(5_000), static fn (): never => throw $fault);
    }

    #[Test]
    public function oneIsNotStartedInsideAnother(): void
    {
        $this->expectException(LogicException::class);

        $this->transaction->run(
            new TimeBound(5_000),
            fn (): mixed => $this->transaction->run(new TimeBound(5_000), static fn (): int => 1),
        );
    }

    /** PostgreSQL reads a zero as no bound. */
    #[Test]
    public function aBoundOfNothingIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new TimeBound(5_000, 0);
    }

    private function boundsUnder(TimeBound $bound): mixed
    {
        return $this->transaction->run($bound, fn (): mixed => $this->connection->fetchOne(self::BOUNDS));
    }
}

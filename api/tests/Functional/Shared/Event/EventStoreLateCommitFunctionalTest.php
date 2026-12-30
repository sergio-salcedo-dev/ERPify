<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Event;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Erpify\Backoffice\Bank\Application\Projection\BankCountReadModel;
use Erpify\Backoffice\Bank\Domain\Event\BankCreatedDomainEvent;
use Erpify\Shared\Event\Application\DomainEventSerializer;
use Erpify\Shared\Event\Application\EventLogHoldReader;
use Erpify\Shared\Event\Application\ProjectionRunner;
use Erpify\Shared\Event\Infrastructure\Messenger\Maintenance\CatchUpProjectionsHandler;
use Erpify\Shared\Event\Infrastructure\Messenger\Maintenance\ReportEventLogHoldHandler;
use Erpify\Shared\Event\Infrastructure\Messenger\Maintenance\ReportEventLogHoldMessage;
use Erpify\Shared\Event\Infrastructure\Persistence\DbalEventLogBound;
use Erpify\Shared\Event\Infrastructure\Persistence\DbalEventStore;
use Erpify\Shared\Event\Infrastructure\Projection\DbalProjectionCheckpointStore;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\ResolvesRowSecurity;
use Erpify\Tests\Support\Database\OwnerConnection;
use Erpify\Tests\Unit\Backoffice\Bank\Domain\Event\Mother\BankSnapshotMother;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * An event takes its place in the log when it is inserted and is seen when its transaction commits, so one may appear
 * below another that was projected already. Two real sessions, because neither sees the other's rows until it commits.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(DbalEventStore::class)]
#[CoversClass(DbalEventLogBound::class)]
#[CoversClass(DbalProjectionCheckpointStore::class)]
#[CoversClass(ProjectionRunner::class)]
#[CoversClass(CatchUpProjectionsHandler::class)]
final class EventStoreLateCommitFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;
    use ResolvesRowSecurity;

    private const string PROJECTION = 'bank_count';

    private Connection $owner;

    private Connection $late;

    private string $organizationId;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $application = $this->service(Connection::class);
        $this->owner = OwnerConnection::beside($application);
        // With the application's configuration, whose middleware tells the database which organization is in context.
        $this->late = DriverManager::getConnection($application->getParams(), $application->getConfiguration());
        $this->organizationId = Uuid::generate();
        $this->owner->executeStatement('TRUNCATE event_store, projection_checkpoint');
        $this->owner->executeStatement(
            "INSERT INTO organization (id, name, created_at, updated_at) VALUES (?, 'Late commit', now(), now())",
            [$this->organizationId],
        );
        $this->service(ScopedTenantContext::class)->enter($this->organizationId);
    }

    protected function tearDown(): void
    {
        $this->late->close();
        $this->service(ScopedTenantContext::class)->leave();
        $this->owner->executeStatement('TRUNCATE event_store, projection_checkpoint');
        $this->owner->executeStatement('DELETE FROM bank_count WHERE organization_id = ?', [$this->organizationId]);
        $this->owner->executeStatement('DELETE FROM organization WHERE id = ?', [$this->organizationId]);
        parent::tearDown();
    }

    /**
     * @param Closure(ProjectionRunner): void $between
     */
    #[DataProvider('provideAnEventCommittedAfterALaterOneIsProjectedAllTheSameCases')]
    #[Test]
    public function anEventCommittedAfterALaterOneIsProjectedAllTheSame(Closure $between): void
    {
        $this->late->beginTransaction();
        $this->bankCreatedOn($this->late);
        $this->bankCreatedOn($this->service(Connection::class));

        $between($this->service(ProjectionRunner::class));
        $this->late->commit();
        $this->service(CatchUpProjectionsHandler::class)();

        $this->assertSame(2, $this->total());
    }

    /**
     * @return iterable<string, array{Closure(ProjectionRunner): void}>
     */
    public static function provideAnEventCommittedAfterALaterOneIsProjectedAllTheSameCases(): iterable
    {
        yield 'after a catch-up' => [static fn (ProjectionRunner $runner) => $runner->catchUp(self::PROJECTION)];
        yield 'after a rebuild' => [static fn (ProjectionRunner $runner) => $runner->rebuild(self::PROJECTION)];
    }

    #[Test]
    public function anEventNobodyCommitsHoldsNothingBackOnceItIsUndone(): void
    {
        $this->late->beginTransaction();
        $this->bankCreatedOn($this->late);
        $this->bankCreatedOn($this->service(Connection::class));
        $this->service(ProjectionRunner::class)->catchUp(self::PROJECTION);
        $this->assertSame(0, $this->total());
        $this->late->rollBack();

        $this->service(CatchUpProjectionsHandler::class)();

        $this->assertSame(1, $this->total());
    }

    /**
     * A transaction that projects keeps the checkpoint to its end. Whether the row was there before or is its own, the
     * tick goes on without it.
     */
    #[DataProvider('provideTheTickNeverWaitsForATransactionThatHoldsAProjectionCases')]
    #[Test]
    public function theTickNeverWaitsForATransactionThatHoldsAProjection(bool $isTheRowThere): void
    {
        $application = $this->service(Connection::class);
        $checkpoints = new DbalProjectionCheckpointStore($this->late);

        if ($isTheRowThere) {
            $checkpoints->reset(self::PROJECTION);
        }

        $this->late->beginTransaction();
        $this->bankCreatedOn($this->late);
        $checkpoints->lockAndRead(self::PROJECTION);
        // A tick that waited would fail here instead of stopping the suite.
        $application->executeStatement("SET lock_timeout = '2s'");

        try {
            $this->service(CatchUpProjectionsHandler::class)();
            $this->late->executeStatement('SELECT pg_sleep(1.1)');
            $logger = $this->createMock(LoggerInterface::class);
            $logger->expects($this->once())->method('error');
            (new ReportEventLogHoldHandler($this->service(EventLogHoldReader::class), $logger))(
                new ReportEventLogHoldMessage(0),
            );
        } finally {
            $application->executeStatement('RESET lock_timeout');
        }

        $this->late->commit();
        $this->service(ProjectionRunner::class)->catchUp(self::PROJECTION);
        $this->assertSame(1, $this->total());
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideTheTickNeverWaitsForATransactionThatHoldsAProjectionCases(): iterable
    {
        yield 'whose checkpoint was there' => [true];
        yield 'whose checkpoint it created' => [false];
    }

    /** Another run may create the row, and a third take it, between looking for it and creating it. */
    #[Test]
    public function theTickNeverWaitsForARowThatAppearedMeanwhile(): void
    {
        $application = $this->service(Connection::class);
        $settings = [$application->getParams(), $application->getDriver(), $application->getConfiguration()];
        $tick = new class (...$settings) extends Connection {
            public ?Closure $meanwhile = null;

            #[Override]
            public function fetchOne(string $query, array $params = [], array $types = []): mixed
            {
                if (\str_contains($query, 'pg_try_advisory')) {
                    $this->meanwhile?->__invoke();
                }

                return parent::fetchOne($query, $params, $types);
            }
        };
        $tick->meanwhile = function (): void {
            (new DbalProjectionCheckpointStore($this->late))->reset(self::PROJECTION);
            $this->late->beginTransaction();
            (new DbalProjectionCheckpointStore($this->late))->lockAndRead(self::PROJECTION);
        };
        $tick->executeStatement("SET lock_timeout = '2s'");

        try {
            $this->assertNull($tick->transactional(
                static fn (): ?int => (new DbalProjectionCheckpointStore($tick))->lockAndReadIfFree(self::PROJECTION),
            ));
        } finally {
            $this->late->rollBack();
            $tick->close();
        }
    }

    /** A projector that ships over a log already written has no event of its own to start it. */
    #[Test]
    public function theTickStartsAProjectionNoRunHasStarted(): void
    {
        $this->bankCreatedOn($this->service(Connection::class));
        $this->assertSame(0, $this->owner->fetchOne('SELECT COUNT(*) FROM projection_checkpoint'));

        $this->service(CatchUpProjectionsHandler::class)();

        $this->assertSame(1, $this->total());
    }

    /** What the transaction in course appended it sees, so its own projections do not wait for it. */
    #[Test]
    public function aTransactionProjectsWhatItAppended(): void
    {
        $connection = $this->service(Connection::class);

        $connection->transactional(function () use ($connection): void {
            $this->bankCreatedOn($connection);
            $this->service(ProjectionRunner::class)->catchUp(self::PROJECTION);
            $this->assertSame(1, $this->total());
        });
    }

    private function bankCreatedOn(Connection $connection): void
    {
        $created = new BankCreatedDomainEvent(Uuid::generate(), BankSnapshotMother::create());
        (new DbalEventStore($connection, $this->service(DomainEventSerializer::class), $this->rowSecurity()))
            ->append($created->ofOrganization($this->organizationId))
        ;
    }

    private function total(): int
    {
        return $this->service(BankCountReadModel::class)->total($this->organizationId);
    }
}

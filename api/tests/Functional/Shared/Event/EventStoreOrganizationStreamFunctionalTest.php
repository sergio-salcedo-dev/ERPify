<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Event;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Erpify\Backoffice\Bank\Domain\Event\BankCreatedDomainEvent;
use Erpify\Backoffice\Bank\Domain\Event\BankDeletedDomainEvent;
use Erpify\Shared\Event\Application\DomainEventSerializer;
use Erpify\Shared\Event\Domain\OrganizationDomainEvent;
use Erpify\Shared\Event\Infrastructure\Persistence\DbalEventStore;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Erpify\Tests\Unit\Backoffice\Bank\Domain\Event\Mother\BankSnapshotMother;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * `event_store_stream_version_uniq` binds a row that names an organization, so two writers of one stream may no longer
 * record the same version: the second waits for the first and numbers after it. Two real connections, because the wait
 * is between transactions and neither sees the other's rows until it commits.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(DbalEventStore::class)]
#[CoversClass(OrganizationDomainEvent::class)]
final class EventStoreOrganizationStreamFunctionalTest extends KernelTestCase
{
    use SeatsAnOrganization;

    private const string LOCK_NOT_AVAILABLE = '55P03';

    private Connection $first;

    private Connection $second;

    private string $bankId;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->enterOrganization();
        $application = $this->service(Connection::class);
        // With the application's configuration, whose middleware tells the database which organization is in context.
        $this->first = DriverManager::getConnection($application->getParams(), $application->getConfiguration());
        $this->second = DriverManager::getConnection($application->getParams(), $application->getConfiguration());
        $this->bankId = Uuid::generate();
    }

    protected function tearDown(): void
    {
        if ($this->first->isTransactionActive()) {
            $this->first->rollBack();
        }
        OwnerConnection::beside($this->first)
            ->executeStatement('DELETE FROM event_store WHERE aggregate_id = ?', [$this->bankId])
        ;
        $this->first->close();
        $this->second->close();
        parent::tearDown();
    }

    #[Test]
    public function theSecondWriterOfAStreamWaitsItsTurnAndTakesTheNextVersion(): void
    {
        $this->first->beginTransaction();
        $this->storeOn($this->first)->append($this->created());

        $deleted = (new BankDeletedDomainEvent($this->bankId))->ofOrganization(FixedTenantContext::ORGANIZATION_ID);
        $waitedIn = $this->statementTheSecondWriterWaitedIn($deleted);
        $this->assertStringContainsString('pg_advisory_xact_lock', $waitedIn, 'it reached the insert, whose snapshot '
            . 'predates the version the first is about to commit');

        $this->first->commit();
        $this->storeOn($this->second)->append($deleted);

        $this->assertSame([1, 2], $this->versions());
    }

    #[Test]
    public function aRedeliveredEventIsStillWrittenOnce(): void
    {
        $created = $this->created();
        $this->storeOn($this->first)->append($created);
        $this->storeOn($this->second)->append($created);

        $this->assertSame([1], $this->versions());
    }

    #[Test]
    public function theRowNamesTheOrganization(): void
    {
        $this->storeOn($this->first)->append($this->created());

        $this->assertSame(
            [FixedTenantContext::ORGANIZATION_ID],
            $this->first->fetchFirstColumn('SELECT tenant_id FROM event_store WHERE aggregate_id = ?', [$this->bankId]),
        );
    }

    private function statementTheSecondWriterWaitedIn(OrganizationDomainEvent $event): string
    {
        $this->second->executeStatement("SET lock_timeout = '200ms'");

        try {
            $this->storeOn($this->second)->append($event);
        } catch (DriverException $driverException) {
            $this->assertSame(self::LOCK_NOT_AVAILABLE, $driverException->getSQLState());

            return $driverException->getQuery()?->getSQL() ?? '';
        } finally {
            $this->second->executeStatement('SET lock_timeout = 0');
        }

        $this->fail('The second writer did not wait for the first.');
    }

    private function created(): BankCreatedDomainEvent
    {
        return (new BankCreatedDomainEvent($this->bankId, BankSnapshotMother::create()))
            ->ofOrganization(FixedTenantContext::ORGANIZATION_ID)
        ;
    }

    /**
     * @return list<int>
     */
    private function versions(): array
    {
        /** @var list<int> */
        return $this->first->fetchFirstColumn(
            'SELECT aggregate_version FROM event_store WHERE aggregate_id = ? ORDER BY sequence',
            [$this->bankId],
        );
    }

    private function storeOn(Connection $connection): DbalEventStore
    {
        return new DbalEventStore($connection, $this->service(DomainEventSerializer::class), $this->rowSecurity());
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    private function service(string $id): object
    {
        $service = self::getContainer()->get($id);
        $this->assertInstanceOf($id, $service);

        return $service;
    }
}

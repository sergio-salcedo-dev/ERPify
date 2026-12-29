<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Event;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Erpify\Backoffice\Bank\Application\Projection\BankCountProjector;
use Erpify\Backoffice\Bank\Application\Projection\BankCountReadModel;
use Erpify\Backoffice\Bank\Domain\Event\BankCreatedDomainEvent;
use Erpify\Shared\Event\Application\DomainEventDeserializer;
use Erpify\Shared\Event\Application\EventStore;
use Erpify\Shared\Event\Application\ProjectionCheckpointStore;
use Erpify\Shared\Event\Application\ProjectionRunner;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Functional\Shared\Event\Fixtures\EventStoreShownInPart;
use Erpify\Tests\Support\Database\OwnerConnection;
use Erpify\Tests\Unit\Backoffice\Bank\Domain\Event\Mother\BankSnapshotMother;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The image that knows nothing of the policies of `event_store` reads the events a projection has pending with a
 * statement that names nobody, here as it wrote it. Over one organization it passes none: it sees them all, or, with
 * nobody in context, sees none and leaves the checkpoint where it is. Over two it would, which is why the
 * database refuses it that step. Its statements run here on a connection of this release, which is let through.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversNothing]
final class EventStoreUnderThePreviousReleaseFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;
    use SeatsAnOrganization;

    private const string PENDING = 'SELECT sequence, event_id, aggregate_id, aggregate_type, aggregate_version, '
        . 'event_name, event_version, payload, metadata, tenant_id, occurred_on, recorded_on '
        . 'FROM event_store '
        . 'WHERE sequence > :after AND event_name IN (:names) '
        . 'ORDER BY sequence ASC LIMIT :limit';

    private const string PROJECTION = 'bank_count';

    private Connection $connection;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = $this->service(Connection::class);
        OwnerConnection::beside($this->connection)->executeStatement('TRUNCATE event_store');
        $this->connection->beginTransaction();
        $this->service(ProjectionCheckpointStore::class)->reset(self::PROJECTION);
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        $this->service(ScopedTenantContext::class)->leave();
        parent::tearDown();
    }

    #[Test]
    public function overOneOrganizationNoEventIsPassedUnseen(): void
    {
        $mine = $this->seatOrganization(Uuid::generate());
        $this->created($mine);
        $this->created($mine);

        $this->service(ScopedTenantContext::class)->leave();
        $this->previousRunner()->catchUp(self::PROJECTION);
        $this->assertSame(0, $this->checkpoint(), 'nobody in context: nothing seen and nothing passed');

        $this->service(ScopedTenantContext::class)->enter($mine);
        $this->previousRunner()->catchUp(self::PROJECTION);
        $this->assertSame(2, $this->total($mine));
    }

    #[Test]
    public function overTwoItPassesTheEventsOfTheOtherOne(): void
    {
        $mine = $this->seatOrganization(Uuid::generate());
        $theirs = $this->seatOrganization(Uuid::generate());
        $this->created($theirs);
        $this->created($mine);

        $this->previousRunner()->catchUp(self::PROJECTION);
        $this->service(ProjectionRunner::class)->catchUp(self::PROJECTION);
        $this->assertSame([1, 0], [$this->total($mine), $this->total($theirs)], 'lost to the release after it too');

        $this->service(ProjectionRunner::class)->rebuild(self::PROJECTION);
        $this->assertSame([1, 1], [$this->total($mine), $this->total($theirs)], 'until it is rebuilt');
    }

    private function previousRunner(): ProjectionRunner
    {
        $pending = fn (int $after, array $names, int $limit): array => $this->connection->fetchFirstColumn(
            'SELECT event_id FROM (' . self::PENDING . ') pending ORDER BY sequence',
            ['after' => $after, 'names' => $names, 'limit' => $limit],
            [
                'after' => ParameterType::INTEGER,
                'names' => ArrayParameterType::STRING,
                'limit' => ParameterType::INTEGER,
            ],
        );

        return new ProjectionRunner(
            new EventStoreShownInPart($this->service(EventStore::class), $pending),
            $this->service(DomainEventDeserializer::class),
            $this->service(ProjectionCheckpointStore::class),
            $this->service(TransactionManager::class),
            [$this->service(BankCountProjector::class)],
        );
    }

    private function created(string $organizationId): void
    {
        $this->service(ScopedTenantContext::class)->enter($organizationId);
        $created = new BankCreatedDomainEvent(Uuid::generate(), BankSnapshotMother::create());
        $this->service(EventStore::class)->append($created->ofOrganization($organizationId));
    }

    private function checkpoint(): int
    {
        return $this->service(ProjectionCheckpointStore::class)->lockAndRead(self::PROJECTION);
    }

    private function total(string $organizationId): int
    {
        $this->service(ScopedTenantContext::class)->enter($organizationId);

        return $this->service(BankCountReadModel::class)->total($organizationId);
    }
}

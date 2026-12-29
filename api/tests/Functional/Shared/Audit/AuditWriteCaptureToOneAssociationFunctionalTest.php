<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Audit;

use Doctrine\Common\EventManager;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Erpify\Shared\Audit\Domain\AuditWriteOperation;
use Erpify\Shared\Audit\Infrastructure\Persistence\AuditedEntityChangeSet;
use Erpify\Shared\Audit\Infrastructure\Persistence\AuditWriteCaptureListener;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Functional\Shared\Audit\Fixtures\ToOne\BackReferenceFixture;
use Erpify\Tests\Functional\Shared\Audit\Fixtures\ToOne\CompositeKeyedFixture;
use Erpify\Tests\Functional\Shared\Audit\Fixtures\ToOne\ReferencedFixture;
use Erpify\Tests\Functional\Shared\Audit\Fixtures\ToOne\ReferringAuditedFixture;
use Erpify\Tests\Functional\Shared\Audit\Fixtures\ToOne\ReferringToCompositeAuditedFixture;
use LogicException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * What the trail records for an audited entity that holds a to-one association, against a real Postgres. No
 * aggregate of the application maps one, so the subject is a set of fixture entities on a second entity
 * manager: the application's connection, configuration and event manager — the registered `onFlush` listener
 * with them — and a mapping driver that sees the fixtures only. Their tables are temporary and the
 * transaction is always rolled back, so neither a table nor a row outlives a case.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(AuditWriteCaptureListener::class)]
#[CoversClass(AuditedEntityChangeSet::class)]
final class AuditWriteCaptureToOneAssociationFunctionalTest extends KernelTestCase
{
    use SeatsAnOrganization;

    /** @var array<string, list<string>> the fixtures' tables, created for the transaction of one case */
    private const array TABLES = [
        ReferencedFixture::TABLE => ['id UUID PRIMARY KEY'],
        ReferringAuditedFixture::TABLE => ['id UUID PRIMARY KEY', 'label VARCHAR(64) NOT NULL', 'referenced_id UUID'],
        BackReferenceFixture::TABLE => ['id UUID PRIMARY KEY', 'owner_id UUID NOT NULL'],
        CompositeKeyedFixture::TABLE => [
            'left_id UUID NOT NULL',
            'right_id UUID NOT NULL',
            'PRIMARY KEY (left_id, right_id)',
        ],
        ReferringToCompositeAuditedFixture::TABLE => [
            'id UUID PRIMARY KEY',
            'composite_left_id UUID NOT NULL',
            'composite_right_id UUID NOT NULL',
        ],
    ];

    private Connection $connection;

    private EntityManagerInterface $fixtures;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();

        $application = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $application);

        $configuration = clone $application->getConfiguration();
        $configuration->setMetadataDriverImpl(new AttributeDriver([__DIR__ . '/Fixtures/ToOne']));
        $configuration->setMetadataCache(new ArrayAdapter());

        $eventManager = $application->getEventManager();
        $this->assertInstanceOf(EventManager::class, $eventManager);

        $this->connection = $application->getConnection();
        $this->fixtures = new EntityManager($this->connection, $configuration, $eventManager);

        $this->connection->beginTransaction();
        $this->enterOrganization();

        foreach (self::TABLES as $table => $columns) {
            $this->connection->executeStatement(
                \sprintf('CREATE TEMPORARY TABLE %s (%s) ON COMMIT DROP', $table, \implode(', ', $columns)),
            );
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->connection) && $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        parent::tearDown();
    }

    public function testCreatingRecordsTheIdOfTheEntityTheAssociationPointsAt(): void
    {
        $id = Uuid::generate();
        $referencedId = Uuid::generate();

        $this->fixtures->persist(new ReferringAuditedFixture($id, 'refers', $this->referenced($referencedId)));
        $this->fixtures->flush();

        $this->assertSame(
            ['old' => null, 'new' => $referencedId],
            $this->recordedChange($id, AuditWriteOperation::CREATED, 'referenced'),
        );
    }

    public function testRepointingRecordsBothIds(): void
    {
        $from = Uuid::generate();
        $to = Uuid::generate();
        $id = $this->stored('refers', $from);

        $this->loaded($id)->referenced = $this->referenced($to);
        $this->fixtures->flush();

        $this->assertSame(
            ['old' => $from, 'new' => $to],
            $this->recordedChange($id, AuditWriteOperation::UPDATED, 'referenced'),
        );
    }

    public function testClearingRecordsTheIdItPointedAtAndNull(): void
    {
        $from = Uuid::generate();
        $id = $this->stored('refers', $from);

        $this->loaded($id)->referenced = null;
        $this->fixtures->flush();

        $this->assertSame(
            ['old' => $from, 'new' => null],
            $this->recordedChange($id, AuditWriteOperation::UPDATED, 'referenced'),
        );
    }

    public function testDeletingRecordsTheIdOfTheEntityTheAssociationPointedAt(): void
    {
        $referencedId = Uuid::generate();
        $id = $this->stored('refers', $referencedId);

        $this->delete($id);

        $this->assertSame(
            ['old' => $referencedId, 'new' => null],
            $this->recordedChange($id, AuditWriteOperation::DELETED, 'referenced'),
        );
        $this->assertSame(
            ['old' => 'refers', 'new' => null],
            $this->recordedChange($id, AuditWriteOperation::DELETED, 'label'),
        );
    }

    public function testDeletingRecordsAnAssociationThatPointedAtNothingAsNull(): void
    {
        $id = $this->stored('refers to nothing', null);

        $this->delete($id);

        $this->assertSame(
            ['old' => null, 'new' => null],
            $this->recordedChange($id, AuditWriteOperation::DELETED, 'referenced'),
        );
    }

    public function testTheInverseSideOfAOneToOneIsNoPartOfAnyRecordedState(): void
    {
        $created = Uuid::generate();
        $this->fixtures->persist(new ReferringAuditedFixture($created, 'created', null));
        $this->fixtures->flush();

        $deleted = $this->stored('deleted', null);
        $this->connection->insert(BackReferenceFixture::TABLE, ['id' => Uuid::generate(), 'owner_id' => $deleted]);
        $this->assertInstanceOf(BackReferenceFixture::class, $this->loaded($deleted)->backReference);
        $this->delete($deleted);

        $this->assertArrayNotHasKey('backReference', $this->recordedChanges($created, AuditWriteOperation::CREATED));
        $this->assertArrayNotHasKey('backReference', $this->recordedChanges($deleted, AuditWriteOperation::DELETED));
    }

    public function testAnUpdateThatLeavesTheAssociationAloneRecordsNothingForIt(): void
    {
        $id = $this->stored('refers', Uuid::generate());

        $this->loaded($id)->label = 'renamed';
        $this->fixtures->flush();

        $changes = $this->recordedChanges($id, AuditWriteOperation::UPDATED);
        $this->assertSame(['label'], \array_keys($changes));
    }

    public function testDeletingAnAssociationToACompositeIdentifierIsRefusedAndNothingIsWritten(): void
    {
        $left = Uuid::generate();
        $right = Uuid::generate();
        $id = Uuid::generate();
        $this->connection->insert(CompositeKeyedFixture::TABLE, ['left_id' => $left, 'right_id' => $right]);
        $this->connection->insert(
            ReferringToCompositeAuditedFixture::TABLE,
            ['id' => $id, 'composite_left_id' => $left, 'composite_right_id' => $right],
        );

        // Created in the same flush, and captured before the deletion that is refused.
        $created = Uuid::generate();
        $this->fixtures->persist(new ReferringAuditedFixture($created, 'created', null));

        $referring = $this->fixtures->find(ReferringToCompositeAuditedFixture::class, $id);
        $this->assertInstanceOf(ReferringToCompositeAuditedFixture::class, $referring);
        $this->fixtures->remove($referring);

        try {
            $this->fixtures->flush();
            $this->fail('A to-one pointing at a composite identifier must be refused.');
        } catch (LogicException $logicException) {
            $this->assertStringContainsString(
                ReferringToCompositeAuditedFixture::class . '::$composite',
                $logicException->getMessage(),
            );
        }

        $this->assertSame(
            [],
            $this->connection->fetchFirstColumn(
                'SELECT action FROM audit_log WHERE resource_id IN (:created, :deleted)',
                ['created' => $created, 'deleted' => $id],
            ),
            'a refused flush must not have written the rows it captured before the refusal',
        );
    }

    public function testAnAssociationToACompositeIdentifierIsRefusedRatherThanRecordedAsNothing(): void
    {
        $composite = new CompositeKeyedFixture(Uuid::generate(), Uuid::generate());
        $this->fixtures->persist($composite);
        $this->fixtures->persist(new ReferringToCompositeAuditedFixture(Uuid::generate(), $composite));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains(ReferringToCompositeAuditedFixture::class . '::$composite');

        $this->fixtures->flush();
    }

    /**
     * Written as rows rather than persisted, so a case that starts from a stored entity performs one flush:
     * the write under test.
     */
    private function stored(string $label, ?string $referencedId): string
    {
        $id = Uuid::generate();

        if (null !== $referencedId) {
            $this->connection->insert(ReferencedFixture::TABLE, ['id' => $referencedId]);
        }

        $this->connection->insert(
            ReferringAuditedFixture::TABLE,
            ['id' => $id, 'label' => $label, 'referenced_id' => $referencedId],
        );

        return $id;
    }

    private function referenced(string $id): ReferencedFixture
    {
        return $this->fixtures->getReference(ReferencedFixture::class, $id)
            ?? $this->fail('The entity manager handed back no reference.');
    }

    private function loaded(string $id): ReferringAuditedFixture
    {
        $referring = $this->fixtures->find(ReferringAuditedFixture::class, $id);
        $this->assertInstanceOf(ReferringAuditedFixture::class, $referring);

        return $referring;
    }

    private function delete(string $id): void
    {
        $this->fixtures->remove($this->loaded($id));
        $this->fixtures->flush();
    }

    /**
     * @return array{old: mixed, new: mixed}
     */
    private function recordedChange(string $resourceId, AuditWriteOperation $operation, string $field): array
    {
        $changes = $this->recordedChanges($resourceId, $operation);
        $this->assertIsArray($changes[$field] ?? null, \sprintf('no change recorded for "%s"', $field));

        $change = $changes[$field];
        $this->assertArrayHasKey('old', $change);
        $this->assertArrayHasKey('new', $change);

        // Rebuilt in a fixed key order: `jsonb` does not keep the order the row was written in.
        return ['old' => $change['old'], 'new' => $change['new']];
    }

    /**
     * The `changes` of the one change row the operation wrote for the resource.
     *
     * @return array<array-key, mixed>
     */
    private function recordedChanges(string $resourceId, AuditWriteOperation $operation): array
    {
        $rows = $this->connection->fetchFirstColumn(
            "SELECT metadata FROM audit_log WHERE level = 'change' AND resource_type = :type AND resource_id = :id "
            . 'AND action = :action',
            [
                'type' => ReferringAuditedFixture::RESOURCE_TYPE,
                'id' => $resourceId,
                'action' => 'AUDIT_FIXTURE_' . $operation->name,
            ],
        );
        $this->assertCount(1, $rows, 'the write must have recorded exactly one change row');
        $this->assertIsString($rows[0]);

        $decoded = \json_decode($rows[0], true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        $this->assertIsArray($decoded['changes'] ?? null);

        return $decoded['changes'];
    }
}

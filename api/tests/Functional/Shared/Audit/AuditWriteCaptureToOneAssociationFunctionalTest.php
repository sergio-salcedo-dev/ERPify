<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Audit;

use Doctrine\Common\EventManager;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Erpify\Shared\Audit\Infrastructure\Persistence\AuditWriteCaptureListener;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\Shared\Audit\Fixtures\ToOne\ReferencedFixture;
use Erpify\Tests\Functional\Shared\Audit\Fixtures\ToOne\ReferringAuditedFixture;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * The deletion snapshot of an audited entity that holds a to-one association, against a real Postgres. No
 * aggregate of the application maps one, so the subject is a pair of fixture entities on a second entity
 * manager: the application's connection, configuration and event manager — the registered `onFlush` listener
 * with them — and a mapping driver that sees the fixtures only. Their tables are temporary and the
 * transaction is always rolled back, so neither a table nor a row outlives a case.
 *
 * @internal
 */
#[CoversClass(AuditWriteCaptureListener::class)]
final class AuditWriteCaptureToOneAssociationFunctionalTest extends KernelTestCase
{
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
        $this->connection->executeStatement(\sprintf(
            'CREATE TEMPORARY TABLE %s (id UUID PRIMARY KEY) ON COMMIT DROP',
            ReferencedFixture::TABLE,
        ));
        $this->connection->executeStatement(\sprintf(
            'CREATE TEMPORARY TABLE %s (id UUID PRIMARY KEY, label VARCHAR(64) NOT NULL, referenced_id UUID NULL) '
            . 'ON COMMIT DROP',
            ReferringAuditedFixture::TABLE,
        ));
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        parent::tearDown();
    }

    public function testDeletingRecordsTheIdOfTheEntityTheAssociationPointedAt(): void
    {
        $referencedId = Uuid::generate();
        $id = $this->stored('refers', $referencedId);

        $this->delete($id);

        $this->assertSame(['old' => $referencedId, 'new' => null], $this->recordedChange($id, 'referenced'));
        $this->assertSame(['old' => 'refers', 'new' => null], $this->recordedChange($id, 'label'));
    }

    public function testDeletingRecordsAnAssociationThatPointedAtNothingAsNull(): void
    {
        $id = $this->stored('refers to nothing', null);

        $this->delete($id);

        $this->assertSame(['old' => null, 'new' => null], $this->recordedChange($id, 'referenced'));
    }

    /**
     * Written as rows rather than persisted, so the only flush a case performs is the deletion under test.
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

    private function delete(string $id): void
    {
        $referring = $this->fixtures->find(ReferringAuditedFixture::class, $id);
        $this->assertInstanceOf(ReferringAuditedFixture::class, $referring);

        $this->fixtures->remove($referring);
        $this->fixtures->flush();
    }

    /**
     * @return array{old: mixed, new: mixed}
     */
    private function recordedChange(string $resourceId, string $field): array
    {
        $metadata = $this->connection->fetchOne(
            "SELECT metadata FROM audit_log WHERE level = 'change' AND resource_type = :type AND resource_id = :id "
            . 'AND action = :action',
            [
                'type' => ReferringAuditedFixture::RESOURCE_TYPE,
                'id' => $resourceId,
                'action' => 'AUDIT_FIXTURE_DELETED',
            ],
        );
        $this->assertIsString($metadata, 'the deletion must have written one change row');

        $decoded = \json_decode($metadata, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        $this->assertIsArray($decoded['changes'] ?? null);
        $this->assertIsArray($decoded['changes'][$field] ?? null, \sprintf('no change recorded for "%s"', $field));

        $change = $decoded['changes'][$field];
        $this->assertArrayHasKey('old', $change);
        $this->assertArrayHasKey('new', $change);

        // Rebuilt in a fixed key order: `jsonb` does not keep the order the row was written in.
        return ['old' => $change['old'], 'new' => $change['new']];
    }
}

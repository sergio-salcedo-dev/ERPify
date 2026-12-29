<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Event\Infrastructure\Persistence;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Erpify\Shared\Event\Infrastructure\Persistence\EventStoreOrganizationForeignKeySchemaListener;
use Erpify\Shared\Event\Infrastructure\Persistence\EventStoreSchemaListener;
use Erpify\Tests\Support\Persistence\SchemaFixture;
use Erpify\Tests\Support\Persistence\SchemaShape;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(EventStoreOrganizationForeignKeySchemaListener::class)]
final class EventStoreOrganizationForeignKeySchemaListenerTest extends TestCase
{
    #[Test]
    public function itAddsTheForeignKeyToTheTableItsSiblingAdds(): void
    {
        $schema = Schema::editor()->addTable(SchemaFixture::table('organization', 'id'))->create();
        $args = new GenerateSchemaEventArgs($this->createStub(EntityManagerInterface::class), $schema);
        (new EventStoreSchemaListener())->postGenerateSchema($args);

        (new EventStoreOrganizationForeignKeySchemaListener())->postGenerateSchema($args);

        $table = $args->getSchema()->getTable('event_store');
        $foreignKey = $table->getForeignKey('fk_event_store_organization');
        $this->assertSame(['tenant_id'], SchemaShape::names($foreignKey->getReferencingColumnNames()));
        $this->assertSame('organization', $foreignKey->getReferencedTableName()->toString());
    }
}

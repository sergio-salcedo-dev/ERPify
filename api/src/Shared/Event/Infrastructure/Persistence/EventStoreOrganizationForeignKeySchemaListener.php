<?php

declare(strict_types=1);

namespace Erpify\Shared\Event\Infrastructure\Persistence;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Tools\ToolEvents;
use Erpify\Shared\Persistence\Infrastructure\InjectedForeignKeySchemaListener;

/**
 * Keeps the foreign key from `event_store` to `organization`, which no association derives because the table has no
 * entity. A row of an organization that is gone would be one nobody can read. It runs after
 * {@see EventStoreSchemaListener}, which adds the table.
 */
#[AsDoctrineListener(event: ToolEvents::postGenerateSchema)]
final class EventStoreOrganizationForeignKeySchemaListener extends InjectedForeignKeySchemaListener
{
    public function __construct()
    {
        parent::__construct(
            table: 'event_store',
            column: 'tenant_id',
            referencedTable: 'organization',
            foreignKey: 'fk_event_store_organization',
        );
    }
}

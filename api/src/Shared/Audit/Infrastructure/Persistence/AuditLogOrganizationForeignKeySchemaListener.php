<?php

declare(strict_types=1);

namespace Erpify\Shared\Audit\Infrastructure\Persistence;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Tools\ToolEvents;
use Erpify\Shared\Persistence\Infrastructure\InjectedForeignKeySchemaListener;

/**
 * Keeps the foreign key from `audit_log` to `organization`, which no association derives because the table has no
 * entity. A row of an organization that is gone would be one nobody can read. It runs after
 * {@see AuditLogSchemaListener}, which adds the table.
 */
#[AsDoctrineListener(event: ToolEvents::postGenerateSchema)]
final class AuditLogOrganizationForeignKeySchemaListener extends InjectedForeignKeySchemaListener
{
    public function __construct()
    {
        parent::__construct(
            table: 'audit_log',
            column: 'organization_id',
            referencedTable: 'organization',
            foreignKey: 'fk_audit_log_organization',
        );
    }
}

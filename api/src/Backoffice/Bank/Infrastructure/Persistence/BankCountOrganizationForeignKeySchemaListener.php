<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Bank\Infrastructure\Persistence;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Tools\ToolEvents;
use Erpify\Shared\Persistence\Infrastructure\InjectedForeignKeySchemaListener;

/**
 * Keeps the foreign key from `bank_count` to `organization`, which no association derives because the organization is
 * referenced by id. A total whose organization is gone would be a row nobody reads. It runs after
 * {@see BankCountSchemaListener}, which adds the table.
 */
#[AsDoctrineListener(event: ToolEvents::postGenerateSchema)]
final class BankCountOrganizationForeignKeySchemaListener extends InjectedForeignKeySchemaListener
{
    public function __construct()
    {
        parent::__construct(
            table: 'bank_count',
            column: 'organization_id',
            referencedTable: 'organization',
            foreignKey: 'fk_bank_count_organization',
        );
    }
}

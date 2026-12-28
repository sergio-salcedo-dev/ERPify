<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Bank\Infrastructure\Persistence;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Tools\ToolEvents;
use Erpify\Shared\Persistence\Infrastructure\InjectedForeignKeySchemaListener;

/**
 * Keeps the foreign key from `bank` to `organization`, which no association derives because the organization is
 * referenced by id. A bank whose organization is gone would be a row no query can reach.
 */
#[AsDoctrineListener(event: ToolEvents::postGenerateSchema)]
final class BankOrganizationForeignKeySchemaListener extends InjectedForeignKeySchemaListener
{
    public function __construct()
    {
        parent::__construct(
            table: 'bank',
            column: 'organization_id',
            referencedTable: 'organization',
            foreignKey: 'fk_bank_organization',
        );
    }
}

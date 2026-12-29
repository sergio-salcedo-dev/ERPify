<?php

declare(strict_types=1);

namespace Erpify\Backoffice\BankAccount\Infrastructure\Persistence\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Tools\ToolEvents;
use Erpify\Shared\Persistence\Infrastructure\InjectedForeignKeySchemaListener;

/**
 * Keeps the foreign key from `bank_account` to `organization`, which no association derives because the organization is
 * referenced by id. An account whose organization is gone
 * would be a row no query can reach.
 */
#[AsDoctrineListener(event: ToolEvents::postGenerateSchema)]
final class BankAccountOrganizationForeignKeySchemaListener extends InjectedForeignKeySchemaListener
{
    public function __construct()
    {
        parent::__construct(
            table: 'bank_account',
            column: 'organization_id',
            referencedTable: 'organization',
            foreignKey: 'fk_bank_account_organization',
        );
    }
}

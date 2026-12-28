<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Bank\Infrastructure\Persistence;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\TableEditor;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Tools\ToolEvents;
use Erpify\Shared\Persistence\Infrastructure\InjectedTableSchemaListener;

/**
 * Injects the `bank_count` read-model table, one row per organization, into Doctrine's in-memory schema. Written
 * through plain DBAL ({@see \Erpify\Backoffice\Bank\Infrastructure\Projection\DbalBankCountReadModel}),
 * no ORM entity. It runs before {@see BankCountOrganizationForeignKeySchemaListener}, which needs the table.
 */
#[AsDoctrineListener(event: ToolEvents::postGenerateSchema, priority: 10)]
final class BankCountSchemaListener extends InjectedTableSchemaListener
{
    public function __construct()
    {
        parent::__construct('bank_count');
    }

    protected function define(TableEditor $table): TableEditor
    {
        return $table
            ->setColumns(
                $this->column('organization_id', Types::GUID)->create(),
                $this->column('total', Types::INTEGER)->setDefaultValue(0)->create(),
                $this->column('updated_at', Types::DATETIMETZ_IMMUTABLE)->create(),
            )
            ->setPrimaryKeyConstraint(
                PrimaryKeyConstraint::editor()->setUnquotedColumnNames('organization_id')->create(),
            )
        ;
    }
}

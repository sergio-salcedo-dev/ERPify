<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Infrastructure\Persistence\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\TableEditor;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Tools\ToolEvents;
use Erpify\Shared\Persistence\Infrastructure\InjectedTableSchemaListener;

/**
 * Injects `document_series` into Doctrine's in-memory schema. The table is written and locked through plain DBAL
 * ({@see DbalDocumentVersionSlots}) and mapped by no entity: its row is the series' mutex and holds nothing a
 * transition reads, so it is not an aggregate. `closed_at` is the one thing it records besides its existence: set once
 * by a series erasure, after which no version can take a slot of the series. Runs before the foreign-key listener that
 * points a document's organization and `series_id` at it, which skips a table the schema does not hold yet.
 */
#[AsDoctrineListener(event: ToolEvents::postGenerateSchema, priority: 10)]
final class DocumentSeriesSchemaListener extends InjectedTableSchemaListener
{
    public function __construct()
    {
        parent::__construct('document_series');
    }

    protected function define(TableEditor $table): TableEditor
    {
        return $table
            ->setColumns(
                $this->column('id', Types::GUID)->create(),
                $this->column('organization_id', Types::GUID)->create(),
                $this->column('created_at', Types::DATETIMETZ_IMMUTABLE)->create(),
                $this->column('closed_at', Types::DATETIMETZ_IMMUTABLE)->setNotNull(false)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create())
            ->setIndexes(
                $this->index('uniq_document_series_organization_id', 'organization_id', 'id')
                    ->setType(IndexType::UNIQUE)
                    ->create(),
            )
        ;
    }
}

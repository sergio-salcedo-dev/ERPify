<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Infrastructure\Persistence\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Tools\ToolEvents;
use Erpify\Shared\Persistence\Infrastructure\InjectedForeignKeySchemaListener;

/**
 * Keeps the foreign key from `document` to `organization`, which no association derives because the organization is
 * referenced by id. A document whose organization is gone would be a row no query can reach.
 */
#[AsDoctrineListener(event: ToolEvents::postGenerateSchema)]
final class DocumentOrganizationForeignKeySchemaListener extends InjectedForeignKeySchemaListener
{
    public function __construct()
    {
        parent::__construct(
            table: 'document',
            column: 'organization_id',
            referencedTable: 'organization',
            foreignKey: 'fk_document_organization',
        );
    }
}

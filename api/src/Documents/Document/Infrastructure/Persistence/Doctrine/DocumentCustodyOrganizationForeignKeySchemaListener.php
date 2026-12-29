<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Infrastructure\Persistence\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Tools\ToolEvents;
use Erpify\Shared\Persistence\Infrastructure\InjectedForeignKeySchemaListener;

/**
 * Keeps the foreign key from `document_custody` to `organization`, which no association derives because the
 * organization is referenced by id. A custody row carries the organization of its document, so the trail is held by
 * the same policy as the document.
 */
#[AsDoctrineListener(event: ToolEvents::postGenerateSchema)]
final class DocumentCustodyOrganizationForeignKeySchemaListener extends InjectedForeignKeySchemaListener
{
    public function __construct()
    {
        parent::__construct(
            table: 'document_custody',
            column: 'organization_id',
            referencedTable: 'organization',
            foreignKey: 'fk_document_custody_organization',
        );
    }
}

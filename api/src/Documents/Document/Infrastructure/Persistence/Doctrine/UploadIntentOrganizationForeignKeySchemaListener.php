<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Infrastructure\Persistence\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Tools\ToolEvents;
use Erpify\Shared\Persistence\Infrastructure\InjectedForeignKeySchemaListener;

/**
 * Keeps the foreign key from `upload_intent` to `organization`, which no association derives because the organization is
 * referenced by id. An upload whose organization is gone could be neither finished nor reaped.
 */
#[AsDoctrineListener(event: ToolEvents::postGenerateSchema)]
final class UploadIntentOrganizationForeignKeySchemaListener extends InjectedForeignKeySchemaListener
{
    public function __construct()
    {
        parent::__construct(
            table: 'upload_intent',
            column: 'organization_id',
            referencedTable: 'organization',
            foreignKey: 'fk_upload_intent_organization',
        );
    }
}

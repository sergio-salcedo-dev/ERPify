<?php

declare(strict_types=1);

namespace Erpify\Shared\Images\Infrastructure\Persistence\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Tools\ToolEvents;
use Erpify\Shared\Persistence\Infrastructure\InjectedForeignKeySchemaListener;

/**
 * Keeps the foreign key from `image` to `organization`, which no association derives because the organization is
 * referenced by id. An image of nobody has no organization and the key says nothing about it.
 */
#[AsDoctrineListener(event: ToolEvents::postGenerateSchema)]
final class ImageOrganizationForeignKeySchemaListener extends InjectedForeignKeySchemaListener
{
    public function __construct()
    {
        parent::__construct(
            table: 'image',
            column: 'organization_id',
            referencedTable: 'organization',
            foreignKey: 'fk_image_organization',
        );
    }
}

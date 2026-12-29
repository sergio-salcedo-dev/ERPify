<?php

declare(strict_types=1);

namespace Erpify\Iam\Session\Infrastructure\Persistence\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Tools\ToolEvents;
use Erpify\Shared\Persistence\Infrastructure\InjectedForeignKeySchemaListener;

/**
 * Keeps the foreign key from `iam_session` to `organization`, which no association derives because the organization is
 * referenced by id. A session whose organization is gone would admit a person to nothing.
 */
#[AsDoctrineListener(event: ToolEvents::postGenerateSchema)]
final class SessionOrganizationForeignKeySchemaListener extends InjectedForeignKeySchemaListener
{
    public function __construct()
    {
        parent::__construct(
            table: 'iam_session',
            column: 'organization_id',
            referencedTable: 'organization',
            foreignKey: 'fk_iam_session_organization',
        );
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Infrastructure\Persistence\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Tools\ToolEvents;
use Erpify\Shared\Persistence\Infrastructure\InjectedForeignKeySchemaListener;

/**
 * Keeps the foreign key from `iam_invitation` to `organization`, which no association derives because the organization
 * is referenced by id. An invitation whose organization is gone would be a link nobody can list or withdraw.
 */
#[AsDoctrineListener(event: ToolEvents::postGenerateSchema)]
final class InvitationOrganizationForeignKeySchemaListener extends InjectedForeignKeySchemaListener
{
    public function __construct()
    {
        parent::__construct(
            table: 'iam_invitation',
            column: 'organization_id',
            referencedTable: 'organization',
            foreignKey: 'fk_iam_invitation_organization',
        );
    }
}

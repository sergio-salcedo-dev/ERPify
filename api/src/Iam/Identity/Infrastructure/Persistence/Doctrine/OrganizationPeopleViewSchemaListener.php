<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Doctrine\ORM\Tools\ToolEvents;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Keeps `organization_people` out of the hands of the tools that know tables only. It is a view a migration writes, so
 * without this every diff would propose to create it, and loading the fixtures would truncate it.
 */
#[AsDoctrineListener(event: ToolEvents::postGenerateSchema)]
#[AutoconfigureTag('doctrine.dbal.schema_filter')]
final class OrganizationPeopleViewSchemaListener
{
    /**
     * @return bool whether the tools may touch the named table
     */
    public function __invoke(string $asset): bool
    {
        return OrganizationPerson::VIEW !== $asset;
    }

    public function postGenerateSchema(GenerateSchemaEventArgs $args): void
    {
        $schema = $args->getSchema();

        if ($schema->hasTable(OrganizationPerson::VIEW)) {
            $args->setSchema($schema->edit()->dropTableByUnquotedName(OrganizationPerson::VIEW)->create());
        }
    }
}

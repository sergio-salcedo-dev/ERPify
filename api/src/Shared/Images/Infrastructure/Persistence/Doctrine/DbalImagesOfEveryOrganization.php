<?php

declare(strict_types=1);

namespace Erpify\Shared\Images\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Erpify\Shared\Images\Domain\ImageId;
use Erpify\Shared\Images\Domain\OwnedOrigin;
use Erpify\Shared\Images\Domain\Repository\ImagesOfEveryOrganization;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * On the connection whose role no row-level security policy holds, because a release names an image and not always an
 * organization, and a person's image has none. Only a worker or a command has that role's credential, so nothing here
 * runs inside a request.
 */
#[AsAlias(ImagesOfEveryOrganization::class)]
final readonly class DbalImagesOfEveryOrganization implements ImagesOfEveryOrganization
{
    public function __construct(
        #[Autowire(service: 'doctrine.dbal.sweep_connection')]
        private Connection $connection,
    ) {
    }

    #[Override]
    public function belongsToAnotherThan(string $organizationId, ImageId $id): bool
    {
        return true === $this->connection->fetchOne(
            'SELECT EXISTS (SELECT 1 FROM image WHERE id = :id AND organization_id <> :organization_id)',
            ['id' => $id->toString(), 'organization_id' => $organizationId],
        );
    }

    #[Override]
    public function remove(ImageId $id): void
    {
        $this->connection->executeStatement('DELETE FROM image WHERE id = :id', ['id' => $id->toString()]);
    }

    #[Override]
    public function originsOfType(string $type, int $limit, ?OwnedOrigin $after = null): array
    {
        $parameters = ['type' => $type, 'limit' => $limit];
        $afterClause = '';

        if ($after instanceof OwnedOrigin) {
            $parameters['after'] = $after->id;
            $parameters['after_organization'] = $after->organizationId;
            $afterClause = ' AND (origin_id, organization_id) '
                . '> (CAST(:after AS UUID), CAST(:after_organization AS UUID))';
        }

        /** @var list<array{organization_id: string, origin_id: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            // `origin_id IS NOT NULL` repeats the partial index's predicate so the planner can prove it and use it.
            'SELECT DISTINCT origin_id, organization_id FROM image WHERE origin_type = :type AND origin_id IS NOT NULL'
            . $afterClause . ' ORDER BY origin_id, organization_id LIMIT :limit',
            $parameters,
            ['limit' => Types::INTEGER],
        );

        return \array_map(
            static fn (array $row): OwnedOrigin => new OwnedOrigin($row['organization_id'], $row['origin_id']),
            $rows,
        );
    }
}

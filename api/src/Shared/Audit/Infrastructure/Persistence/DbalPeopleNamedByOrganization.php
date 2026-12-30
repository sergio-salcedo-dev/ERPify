<?php

declare(strict_types=1);

namespace Erpify\Shared\Audit\Infrastructure\Persistence;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Erpify\Shared\Audit\Application\PeopleNamedByOrganization;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * One grouped read for each axis over the whole trail, on the connection no row-level security policy holds. A read
 * per organization would walk the same rows once for each of them. What it returns grows with the people of every
 * organization and not with the rows, so it is not paged.
 */
#[AsAlias(PeopleNamedByOrganization::class)]
final readonly class DbalPeopleNamedByOrganization implements PeopleNamedByOrganization
{
    public function __construct(
        #[Autowire(service: 'doctrine.dbal.sweep_connection')]
        private Connection $connection,
    ) {
    }

    #[Override]
    public function asResource(array $personTypes): array
    {
        return $this->byOrganization(
            'SELECT organization_id, resource_id AS person_id FROM audit_log '
            . 'WHERE resource_type IN (:types) AND resource_erased = FALSE AND resource_id IS NOT NULL '
            . 'AND organization_id IS NOT NULL GROUP BY organization_id, resource_id',
            ['types' => $personTypes],
        );
    }

    #[Override]
    public function asActor(): array
    {
        return $this->byOrganization(
            'SELECT organization_id, actor_id AS person_id FROM audit_log '
            . "WHERE actor_type = 'user' AND actor_erased = FALSE "
            . 'AND organization_id IS NOT NULL GROUP BY organization_id, actor_id',
        );
    }

    /**
     * @param array<string, list<string>> $parameters
     *
     * @return array<string, list<string>>
     */
    private function byOrganization(string $sql, array $parameters = []): array
    {
        /** @var list<array{organization_id: string, person_id: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            $sql,
            $parameters,
            \array_map(static fn (): ArrayParameterType => ArrayParameterType::STRING, $parameters),
        );
        $people = [];

        foreach ($rows as $row) {
            $people[$row['organization_id']][] = $row['person_id'];
        }

        return $people;
    }
}

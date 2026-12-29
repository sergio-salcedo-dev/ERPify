<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Application\PeopleOfEveryOrganization;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * On the connection no row-level security policy holds: on any other an organization would seem to have nobody, and
 * everybody its rows name would be reported.
 */
#[AsAlias(PeopleOfEveryOrganization::class)]
final readonly class DbalPeopleOfEveryOrganization implements PeopleOfEveryOrganization
{
    public function __construct(
        #[Autowire(service: 'doctrine.dbal.sweep_connection')]
        private Connection $connection,
    ) {
    }

    #[Override]
    public function organizationIds(): array
    {
        /** @var list<string> */
        return $this->connection->fetchFirstColumn('SELECT id FROM organization ORDER BY id');
    }

    #[Override]
    public function idsOf(string $organizationId): array
    {
        /** @var list<string> */
        return $this->connection->fetchFirstColumn(
            <<<'SQL'
                SELECT m.user_id FROM membership m WHERE m.organization_id = :organization_id
                UNION
                SELECT p.id FROM organization_people p WHERE p.organization_id = :organization_id
                UNION
                SELECT i.invited_user_id FROM iam_invitation i
                WHERE i.organization_id = :organization_id AND i.status <> 'ACCEPTED'
                SQL,
            ['organization_id' => $organizationId],
        );
    }
}

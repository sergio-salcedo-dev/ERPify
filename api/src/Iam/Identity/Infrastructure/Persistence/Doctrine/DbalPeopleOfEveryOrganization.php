<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Application\PeopleOfEveryOrganization;
use Erpify\Iam\Identity\Domain\Enum\IdentityStatus;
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
            'SELECT user_id FROM membership WHERE organization_id = :organization_id',
            ['organization_id' => $organizationId],
        );
    }

    #[Override]
    public function idsThatNeverHadACredential(): array
    {
        /** @var list<string> */
        return $this->connection->fetchFirstColumn(
            'SELECT id FROM identity_user WHERE status IN (:statuses)',
            ['statuses' => [IdentityStatus::INVITED->value, IdentityStatus::REVOKED->value]],
            ['statuses' => ArrayParameterType::STRING],
        );
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Application\AccountsOfNoOrganization;
use Erpify\Iam\Identity\Domain\Enum\IdentityStatus;
use Override;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * On the connection no row-level security policy holds: any other sees the memberships of one organization at most, and
 * would report the members of all the others as nobody's.
 */
final readonly class DbalAccountsOfNoOrganization implements AccountsOfNoOrganization
{
    public function __construct(
        #[Autowire(service: 'doctrine.dbal.sweep_connection')]
        private Connection $connection,
    ) {
    }

    #[Override]
    public function all(): array
    {
        /** @var array<string, string> $statuses */
        $statuses = $this->connection->fetchAllKeyValue(
            <<<'SQL'
                SELECT id, status
                FROM identity_user
                WHERE status <> :withdrawn
                  AND NOT EXISTS (SELECT 1 FROM membership WHERE membership.user_id = identity_user.id)
                ORDER BY id
                SQL,
            ['withdrawn' => IdentityStatus::REVOKED->value],
        );

        return \array_map(IdentityStatus::from(...), $statuses);
    }
}

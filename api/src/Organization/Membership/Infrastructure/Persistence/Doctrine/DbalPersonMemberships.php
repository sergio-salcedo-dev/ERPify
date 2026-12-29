<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Connection;
use Erpify\Organization\Membership\Application\HeldMembership;
use Erpify\Organization\Membership\Application\PersonMemberships;
use Erpify\Organization\Membership\Domain\Enum\MembershipStatus;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecurityOrganization;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * {@see PersonMemberships} in one statement, by plain DBAL: it reads two tables of two modules and hydrates neither.
 */
#[AsAlias(PersonMemberships::class)]
final readonly class DbalPersonMemberships implements PersonMemberships
{
    public function __construct(private Connection $connection, private RowSecurityOrganization $rowSecurity)
    {
    }

    #[Override]
    public function of(string $userId): array
    {
        /** @var list<array{id: string, organization_id: string, name: string, status: string}> $rows */
        $rows = $this->rowSecurity->provenBy($userId, fn (): array => $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT m.id, m.organization_id, o.name, m.status
                FROM membership m
                JOIN organization o ON o.id = m.organization_id
                WHERE m.user_id = CAST(:userId AS UUID)
                ORDER BY m.created_at, m.id
                SQL,
            ['userId' => $userId],
        ));

        return \array_map(static fn (array $row): HeldMembership => new HeldMembership(
            $row['id'],
            $row['organization_id'],
            $row['name'],
            MembershipStatus::from($row['status']),
        ), $rows);
    }
}

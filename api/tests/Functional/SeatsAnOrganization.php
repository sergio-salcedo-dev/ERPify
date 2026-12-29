<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional;

use Doctrine\DBAL\Connection;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;

/**
 * An organization that exists, and is the one in context, for a test that reaches a tenant-owned row without a request.
 *
 * The row is left behind, as {@see SeedsAnOrganizationMember} leaves its own: rows of the shared test database
 * reference it, and the id is the one a functional session is admitted under.
 *
 * @phpstan-require-extends \Symfony\Bundle\FrameworkBundle\Test\KernelTestCase
 */
trait SeatsAnOrganization
{
    use ResolvesRowSecurity;

    private function enterOrganization(string $organizationId = FixedTenantContext::ORGANIZATION_ID): string
    {
        $this->seatOrganization($organizationId);

        $context = self::getContainer()->get(ScopedTenantContext::class);
        self::assertInstanceOf(ScopedTenantContext::class, $context);
        $context->enter($organizationId);

        return $organizationId;
    }

    private function seatOrganization(string $organizationId = FixedTenantContext::ORGANIZATION_ID): string
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        $connection->executeStatement(
            'INSERT INTO organization (id, name, created_at, updated_at) '
            . 'VALUES (CAST(:id AS UUID), :name, NOW(), NOW()) ON CONFLICT (id) DO NOTHING',
            ['id' => $organizationId, 'name' => 'Functional ' . \substr($organizationId, -4)],
        );

        return $organizationId;
    }

    /**
     * Makes somebody a member of an organization, seating it, in the caller's transaction where it holds one. Naming
     * the roles leaves them an active member with exactly those, whatever an earlier test left behind; without, a
     * member already there stays as they are and a new one holds none.
     *
     * @param list<string>|null $roleValues
     */
    private function seatMember(
        string $userId,
        string $organizationId = FixedTenantContext::ORGANIZATION_ID,
        ?array $roleValues = null,
        string $status = 'ACTIVE',
    ): void {
        $this->seatOrganization($organizationId);

        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        $this->rowSecurity()->actingFor($organizationId, static fn (): int|string => $connection->executeStatement(
            'INSERT INTO membership (id, user_id, organization_id, roles, status, created_at, updated_at) '
            . 'VALUES (CAST(:id AS UUID), CAST(:user AS UUID), CAST(:organization AS UUID), CAST(:roles AS JSON), '
            . ':status, :at, :at) ON CONFLICT '
            . (null === $roleValues
                ? 'DO NOTHING'
                : '(user_id, organization_id) DO UPDATE SET roles = EXCLUDED.roles, status = EXCLUDED.status'),
            [
                'id' => Uuid::generate(),
                'user' => $userId,
                'organization' => $organizationId,
                'roles' => \json_encode($roleValues ?? [], JSON_THROW_ON_ERROR),
                'status' => $status,
                'at' => SystemClock::now()->format('Y-m-d H:i:s'),
            ],
        ));
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional;

use Doctrine\DBAL\Connection;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecurityOrganization;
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
    private function enterOrganization(string $organizationId = FixedTenantContext::ORGANIZATION_ID): string
    {
        $this->seatOrganization($organizationId);

        $context = self::getContainer()->get(ScopedTenantContext::class);
        self::assertInstanceOf(ScopedTenantContext::class, $context);
        $context->enter($organizationId);

        return $organizationId;
    }

    /**
     * The one the container's connections ask, for an adapter a test builds by hand.
     */
    private function rowSecurity(): RowSecurityOrganization
    {
        $rowSecurity = self::getContainer()->get(RowSecurityOrganization::class);
        self::assertInstanceOf(RowSecurityOrganization::class, $rowSecurity);

        return $rowSecurity;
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
     * Makes somebody a member of an organization, seating it, in the caller's transaction where it holds one.
     */
    private function seatMember(string $userId, string $organizationId = FixedTenantContext::ORGANIZATION_ID): void
    {
        $this->seatOrganization($organizationId);

        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        $this->rowSecurity()->actingFor($organizationId, static fn (): int|string => $connection->executeStatement(
            'INSERT INTO membership (id, user_id, organization_id, created_at, updated_at) '
            . 'VALUES (CAST(:id AS UUID), CAST(:user AS UUID), CAST(:organization AS UUID), :at, :at) '
            . 'ON CONFLICT DO NOTHING',
            [
                'id' => Uuid::generate(),
                'user' => $userId,
                'organization' => $organizationId,
                'at' => SystemClock::now()->format('Y-m-d H:i:s'),
            ],
        ));
    }
}

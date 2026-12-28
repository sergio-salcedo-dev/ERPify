<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional;

use Doctrine\DBAL\Connection;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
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
}

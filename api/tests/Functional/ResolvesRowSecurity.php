<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional;

use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecurityOrganization;

/**
 * The one the container's connections ask, so an adapter a test builds by hand moves the application's own connection.
 *
 * @phpstan-require-extends \Symfony\Bundle\FrameworkBundle\Test\KernelTestCase
 */
trait ResolvesRowSecurity
{
    private function rowSecurity(): RowSecurityOrganization
    {
        $rowSecurity = self::getContainer()->get(RowSecurityOrganization::class);
        self::assertInstanceOf(RowSecurityOrganization::class, $rowSecurity);

        return $rowSecurity;
    }
}

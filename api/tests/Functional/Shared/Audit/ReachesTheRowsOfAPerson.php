<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Audit;

use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecurityOrganization;

/**
 * What the erasure's passes ask the database with, from the container so it moves the application's own connection.
 *
 * @phpstan-require-extends \Symfony\Bundle\FrameworkBundle\Test\KernelTestCase
 */
trait ReachesTheRowsOfAPerson
{
    private function rowSecurity(): RowSecurityOrganization
    {
        $rowSecurity = self::getContainer()->get(RowSecurityOrganization::class);
        self::assertInstanceOf(RowSecurityOrganization::class, $rowSecurity);

        return $rowSecurity;
    }
}

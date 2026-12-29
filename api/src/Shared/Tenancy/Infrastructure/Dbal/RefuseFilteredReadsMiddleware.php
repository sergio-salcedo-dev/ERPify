<?php

declare(strict_types=1);

namespace Erpify\Shared\Tenancy\Infrastructure\Dbal;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsMiddleware;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Override;
use SensitiveParameter;

/**
 * Makes the `sweep` connection fail where a row-level security policy would answer it with fewer rows. A sweep that
 * finds nothing to do and one that cannot see what there is to do answer the same empty list; with `row_security` off
 * the second is an error (`42501`), so a sweep pointed at a role the policies hold stops instead of looking idle.
 *
 * It takes nothing from the role the connection is meant for, which bypasses the policies.
 */
#[AsMiddleware(connections: ['sweep'])]
final readonly class RefuseFilteredReadsMiddleware implements Middleware
{
    #[Override]
    public function wrap(Driver $driver): Driver
    {
        return new class ($driver) extends AbstractDriverMiddleware {
            #[Override]
            public function connect(#[SensitiveParameter] array $params): DriverConnection
            {
                $connection = parent::connect($params);
                $connection->exec('SET row_security = off');

                return $connection;
            }
        };
    }
}

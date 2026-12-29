<?php

declare(strict_types=1);

namespace Erpify\Shared\Tenancy\Infrastructure\Dbal;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsMiddleware;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;
use Override;

/**
 * Makes every statement of the application's connection run under the organization of {@see RowSecurityOrganization},
 * which is what the row-level security policies compare with.
 *
 * It sits next to the driver, inside the middlewares that record queries: the setting is not one of the
 * application's queries.
 */
#[AsMiddleware(connections: ['default'], priority: 1000)]
final readonly class RowSecurityMiddleware implements Middleware
{
    public function __construct(private RowSecurityOrganization $organization)
    {
    }

    #[Override]
    public function wrap(Driver $driver): Driver
    {
        return new RowSecurityDriver($driver, $this->organization);
    }
}

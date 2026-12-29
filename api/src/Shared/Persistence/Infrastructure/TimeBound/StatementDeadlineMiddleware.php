<?php

declare(strict_types=1);

namespace Erpify\Shared\Persistence\Infrastructure\TimeBound;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsMiddleware;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;
use Override;

/**
 * Puts {@see StatementDeadlineConnection} next to the driver, inside the one that sends the row-level security
 * settings, which are statements like any other and wait like one.
 */
#[AsMiddleware(connections: ['default'], priority: 1100)]
final readonly class StatementDeadlineMiddleware implements Middleware
{
    public function __construct(private StatementDeadline $deadline)
    {
    }

    #[Override]
    public function wrap(Driver $driver): Driver
    {
        return new StatementDeadlineDriver($driver, $this->deadline);
    }
}

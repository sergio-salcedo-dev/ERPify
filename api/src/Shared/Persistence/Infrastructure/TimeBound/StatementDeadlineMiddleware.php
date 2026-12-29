<?php

declare(strict_types=1);

namespace Erpify\Shared\Persistence\Infrastructure\TimeBound;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsMiddleware;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Override;
use SensitiveParameter;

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
        return new class ($driver, $this->deadline) extends AbstractDriverMiddleware {
            public function __construct(Driver $driver, private readonly StatementDeadline $statementDeadline)
            {
                parent::__construct($driver);
            }

            #[Override]
            public function connect(#[SensitiveParameter] array $params): Connection
            {
                return new StatementDeadlineConnection(parent::connect($params), $this->statementDeadline);
            }
        };
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Shared\Persistence\Infrastructure\TimeBound;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Override;
use SensitiveParameter;

/**
 * Opens connections whose statements get what is left of the {@see StatementDeadline}.
 */
final class StatementDeadlineDriver extends AbstractDriverMiddleware
{
    public function __construct(Driver $driver, private readonly StatementDeadline $deadline)
    {
        parent::__construct($driver);
    }

    #[Override]
    public function connect(#[SensitiveParameter] array $params): Connection
    {
        return new StatementDeadlineConnection(parent::connect($params), $this->deadline);
    }
}

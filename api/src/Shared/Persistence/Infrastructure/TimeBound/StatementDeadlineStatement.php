<?php

declare(strict_types=1);

namespace Erpify\Shared\Persistence\Infrastructure\TimeBound;

use Closure;
use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Override;

/** A prepared statement is bound when it runs, since it may be kept and run again later. */
final class StatementDeadlineStatement extends AbstractStatementMiddleware
{
    /**
     * @param Closure(): void $tell
     */
    public function __construct(Statement $statement, private readonly Closure $tell)
    {
        parent::__construct($statement);
    }

    #[Override]
    public function execute(): Result
    {
        ($this->tell)();

        return parent::execute();
    }
}

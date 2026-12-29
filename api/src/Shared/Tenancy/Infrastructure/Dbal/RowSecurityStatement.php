<?php

declare(strict_types=1);

namespace Erpify\Shared\Tenancy\Infrastructure\Dbal;

use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Override;

final class RowSecurityStatement extends AbstractStatementMiddleware
{
    public function __construct(
        Statement $statement,
        private readonly RowSecuritySetting $setting,
        private readonly string $sql,
    ) {
        parent::__construct($statement);
    }

    #[Override]
    public function execute(): Result
    {
        $this->setting->alignFor($this->sql);

        try {
            return parent::execute();
        } finally {
            $this->setting->forgetAfter($this->sql);
        }
    }
}

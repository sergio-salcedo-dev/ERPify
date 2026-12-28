<?php

declare(strict_types=1);

namespace Erpify\Shared\Tenancy\Infrastructure\Dbal;

use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Override;

/**
 * Aligns {@see RowSecuritySetting} before each statement. A prepared one is aligned when it runs and not when it is
 * prepared, because it may be kept and run again for somebody else.
 *
 * What it does not see is the native handle: a statement sent through `getNativeConnection()` runs under whatever
 * the last one left.
 */
final class RowSecurityConnection extends AbstractConnectionMiddleware
{
    public function __construct(Connection $connection, private readonly RowSecuritySetting $setting)
    {
        parent::__construct($connection);
    }

    #[Override]
    public function prepare(string $sql): Statement
    {
        return new RowSecurityStatement(parent::prepare($sql), $this->setting, $sql);
    }

    #[Override]
    public function query(string $sql): Result
    {
        $this->setting->alignFor($sql);

        try {
            return parent::query($sql);
        } finally {
            $this->setting->forgetAfter($sql);
        }
    }

    #[Override]
    public function exec(string $sql): int|string
    {
        $this->setting->alignFor($sql);

        try {
            return parent::exec($sql);
        } finally {
            $this->setting->forgetAfter($sql);
        }
    }

    #[Override]
    public function commit(): void
    {
        $this->setting->forget();

        parent::commit();
    }

    #[Override]
    public function rollBack(): void
    {
        $this->setting->forget();

        parent::rollBack();
    }
}

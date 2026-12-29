<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Organization;

use Doctrine\DBAL\Connection;
use Erpify\Shared\Tenancy\Application\IsolationDebts;
use Erpify\Tests\Support\TenancyRegistryCopy;
use Override;

/**
 * The real reader over a copy of the registries in which nothing is owed, made when it is asked and left nowhere.
 *
 * @internal
 */
final readonly class SettledIsolationDebts implements IsolationDebts
{
    public function __construct(private Connection $connection)
    {
    }

    #[Override]
    public function outstanding(): array
    {
        $registries = TenancyRegistryCopy::settled();

        try {
            return $registries->debts($this->connection)->outstanding();
        } finally {
            $registries->discard();
        }
    }
}

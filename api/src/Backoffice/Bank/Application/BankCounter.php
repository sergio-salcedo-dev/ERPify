<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Bank\Application;

use Erpify\Backoffice\Bank\Application\Projection\BankCountReadModel;
use Erpify\Shared\Tenancy\Application\TenantContext;

/**
 * How many banks the organization in context has, read from the projection.
 */
final readonly class BankCounter
{
    public function __construct(
        private BankCountReadModel $bankCountReadModel,
        private TenantContext $tenant,
    ) {
    }

    public function total(): int
    {
        return $this->bankCountReadModel->total($this->tenant->organizationId());
    }
}

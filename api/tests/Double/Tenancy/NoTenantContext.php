<?php

declare(strict_types=1);

namespace Erpify\Tests\Double\Tenancy;

use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Tenancy\Application\TenantNotInContext;
use Override;

/**
 * Work that acts for no organization, as the operator's erasure does.
 *
 * @internal
 */
final readonly class NoTenantContext implements TenantContext
{
    #[Override]
    public function organizationId(): string
    {
        throw new TenantNotInContext();
    }
}

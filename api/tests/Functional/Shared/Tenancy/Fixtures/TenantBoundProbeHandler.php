<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Tenancy\Fixtures;

use Erpify\Shared\Tenancy\Infrastructure\Messenger\TenantBound;

/**
 * A handler that declares it acts for one organization, for a case that delivers it a message naming none.
 *
 * @internal
 */
#[TenantBound]
final class TenantBoundProbeHandler
{
    public int $calls = 0;

    public function __invoke(): void
    {
        ++$this->calls;
    }
}

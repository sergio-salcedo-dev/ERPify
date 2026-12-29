<?php

declare(strict_types=1);

namespace Erpify\Tests\Double\Tenancy;

use Erpify\Shared\Tenancy\Application\OrganizationScope;
use Override;

/**
 * Runs the work and keeps which organization each piece of it was put in.
 *
 * @internal
 */
final class RecordingOrganizationScope implements OrganizationScope
{
    /** @var list<string> */
    public array $entered = [];

    #[Override]
    public function within(string $organizationId, callable $work): mixed
    {
        $this->entered[] = $organizationId;

        return $work();
    }
}

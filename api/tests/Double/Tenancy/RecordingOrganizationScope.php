<?php

declare(strict_types=1);

namespace Erpify\Tests\Double\Tenancy;

use Erpify\Shared\Tenancy\Application\OrganizationScope;
use Override;

/** Runs the work and says which organization it ran for; `$current` is the one a double inside the work can read. */
final class RecordingOrganizationScope implements OrganizationScope
{
    public ?string $current = null;

    #[Override]
    public function within(string $organizationId, callable $work): mixed
    {
        $outer = $this->current;
        $this->current = $organizationId;

        try {
            return $work();
        } finally {
            $this->current = $outer;
        }
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Tests\Double\Tenancy;

use Erpify\Shared\Tenancy\Application\OrganizationScope;
use Override;

/**
 * Runs the work, keeps which organization each piece of it was put in, and says in `$current` which one it is running for,
 * for a double inside the work to read.
 *
 * @internal
 */
final class RecordingOrganizationScope implements OrganizationScope
{
    /** @var list<string> */
    public array $entered = [];

    public ?string $current = null;

    #[Override]
    public function within(string $organizationId, callable $work): mixed
    {
        $this->entered[] = $organizationId;
        $outer = $this->current;
        $this->current = $organizationId;

        try {
            return $work();
        } finally {
            $this->current = $outer;
        }
    }
}

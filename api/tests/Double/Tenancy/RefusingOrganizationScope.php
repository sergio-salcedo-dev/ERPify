<?php

declare(strict_types=1);

namespace Erpify\Tests\Double\Tenancy;

use Erpify\Shared\Tenancy\Application\OrganizationScope;
use Override;
use RuntimeException;

/**
 * Every item of one organization fails, whatever it is, and the others run for real.
 */
final readonly class RefusingOrganizationScope implements OrganizationScope
{
    public function __construct(private OrganizationScope $inner, private string $broken)
    {
    }

    #[Override]
    public function within(string $organizationId, callable $work): mixed
    {
        if ($organizationId === $this->broken) {
            throw new RuntimeException('Nothing of this organization works.');
        }

        return $this->inner->within($organizationId, $work);
    }
}

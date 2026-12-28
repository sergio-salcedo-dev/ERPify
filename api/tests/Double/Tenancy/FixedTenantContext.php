<?php

declare(strict_types=1);

namespace Erpify\Tests\Double\Tenancy;

use Erpify\Shared\Tenancy\Application\TenantContext;
use Override;

/**
 * One organization, for a subject that asks which one it acts for.
 */
final readonly class FixedTenantContext implements TenantContext
{
    /** The organization the fixtures seed and a functional session is admitted under. */
    public const string ORGANIZATION_ID = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50';

    public const string OTHER_ORGANIZATION_ID = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4aff';

    public function __construct(private string $organizationId = self::ORGANIZATION_ID)
    {
    }

    #[Override]
    public function organizationId(): string
    {
        return $this->organizationId;
    }
}

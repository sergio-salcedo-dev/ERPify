<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate\TenantIsolation;

use Erpify\Tests\Support\TenantRouteProbe;
use OutOfBoundsException;

/**
 * One organization of the harness: its administrator, and every value it holds under the name
 * `api/.tenant-isolation-policy` calls it by. Each value is unique to it, so finding one in an answer given to the
 * other organization is a leak.
 *
 * @internal
 */
final readonly class SeededOrganization
{
    /** How many banks each organization is given. */
    public const int BANKS = 2;

    /**
     * @param array<string, string> $values by resource name
     */
    public function __construct(public string $id, public string $administratorId, private array $values)
    {
    }

    public function value(string $resource): string
    {
        return TenantRouteProbe::CALLER === $resource
            ? $this->administratorId
            : $this->values[$resource] ?? throw new OutOfBoundsException(\sprintf(
                '"%s" is not a resource the harness seeds. TwoOrganizations holds them.',
                $resource,
            ));
    }

    /**
     * @return array<string, string> every value of the organization, by what it is
     */
    public function sentinels(): array
    {
        return ['organization' => $this->id, ...$this->values];
    }
}

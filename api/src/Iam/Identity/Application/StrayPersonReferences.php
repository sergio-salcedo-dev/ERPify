<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

/**
 * The verdict of {@see ReconcilePeopleOfOrganizations}: the live people whom the rows of an organization still name
 * although it does not have them, by organization and by place.
 */
final readonly class StrayPersonReferences
{
    /**
     * @param array<string, array<string, non-empty-list<string>>> $byOrganization person ids by axis key
     */
    public function __construct(
        public array $byOrganization,
    ) {
    }

    public function found(): bool
    {
        return [] !== $this->byOrganization;
    }

    public function total(): int
    {
        $total = 0;

        foreach ($this->byOrganization as $byAxis) {
            $total += \array_sum(\array_map(\count(...), $byAxis));
        }

        return $total;
    }
}

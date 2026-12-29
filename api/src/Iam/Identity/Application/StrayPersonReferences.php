<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

/**
 * The verdict of {@see ReconcilePeopleOfOrganizations}: the live people whom the rows of an organization still name
 * although it does not have them, by organization and by place, and the re-sweeps of an organization that never ended.
 */
final readonly class StrayPersonReferences
{
    /**
     * @param array<string, array<string, non-empty-list<string>>> $byOrganization person ids by axis key
     * @param array<string, non-empty-list<string>>                $overdue        whom a re-sweep of an organization
     *                                                                             should have finished with by now
     */
    public function __construct(
        public array $byOrganization,
        public array $overdue = [],
    ) {
    }

    public function found(): bool
    {
        return [] !== $this->byOrganization || [] !== $this->overdue;
    }

    public function total(): int
    {
        $total = \array_sum(\array_map(\count(...), $this->overdue));

        foreach ($this->byOrganization as $byAxis) {
            $total += \array_sum(\array_map(\count(...), $byAxis));
        }

        return $total;
    }
}

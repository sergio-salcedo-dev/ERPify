<?php

declare(strict_types=1);

namespace Erpify\Organization\Organization\Domain\Repository;

use Erpify\Organization\Organization\Domain\Entity\Organization;
use LogicException;

/**
 * Aggregate-lifecycle port for {@see Organization}.
 */
interface OrganizationRepository
{
    public function save(Organization $organization): void;

    public function findById(string $id): ?Organization;

    /**
     * The installation's organization while it holds one, or `null` before it has any.
     *
     * @throws LogicException when it holds several: none of them is the installation's
     */
    public function findTheOnlyOne(): ?Organization;

    /**
     * How many organizations the installation holds, for a caller that may assume the only one but must not
     * pick among several.
     */
    public function count(): int;

    /**
     * Holds the names of the installation until the transaction ends. MUST run inside one, and before the names are
     * read: whatever creates or renames an organization takes it, so two of them cannot both find a name free.
     */
    public function holdNames(): void;

    /**
     * @return list<string> the name of every organization
     */
    public function names(): array;
}

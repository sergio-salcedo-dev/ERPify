<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Organization\Organization\Application;

use Erpify\Organization\Organization\Domain\Entity\Organization;
use Erpify\Organization\Organization\Domain\Repository\OrganizationRepository;
use LogicException;
use Override;

/**
 * In-memory {@see OrganizationRepository} that records saves, and whether the names were held when they were read.
 *
 * @internal
 */
final class InMemoryOrganizationRepository implements OrganizationRepository
{
    /** @var list<Organization> */
    public array $saved = [];

    /** @var list<string> */
    public array $held = [];

    private bool $namesAreHeld = false;

    #[Override]
    public function save(Organization $organization): void
    {
        $this->saved[] = $organization;
    }

    #[Override]
    public function findById(string $id): ?Organization
    {
        foreach ($this->saved as $organization) {
            if ($organization->getId() === $id) {
                return $organization;
            }
        }

        return null;
    }

    #[Override]
    public function findTheOnlyOne(): ?Organization
    {
        if (\count($this->saved) > 1) {
            throw new LogicException('several');
        }

        return $this->saved[0] ?? null;
    }

    #[Override]
    public function count(): int
    {
        return \count($this->saved);
    }

    #[Override]
    public function holdNames(): void
    {
        $this->namesAreHeld = true;
    }

    #[Override]
    public function names(): array
    {
        if (!$this->namesAreHeld) {
            throw new LogicException('The names were read before they were held.');
        }

        return \array_map(static fn (Organization $organization): string => $organization->name(), $this->saved);
    }

    #[Override]
    public function hold(string $id): void
    {
        if (!$this->findById($id) instanceof Organization) {
            throw new LogicException('The organization to hold is not there.');
        }

        $this->held[] = $id;
    }
}

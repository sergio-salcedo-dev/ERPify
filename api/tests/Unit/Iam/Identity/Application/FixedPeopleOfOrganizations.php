<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\PeopleOfEveryOrganization;
use Override;

/**
 * @internal
 */
final readonly class FixedPeopleOfOrganizations implements PeopleOfEveryOrganization
{
    /**
     * @param array<string, list<string>> $people             person ids by organization
     * @param list<string>                $withoutACredential
     */
    public function __construct(private array $people, private array $withoutACredential = [])
    {
    }

    #[Override]
    public function organizationIds(): array
    {
        return \array_keys($this->people);
    }

    #[Override]
    public function idsOf(string $organizationId): array
    {
        return $this->people[$organizationId] ?? [];
    }

    #[Override]
    public function idsThatNeverHadACredential(): array
    {
        return $this->withoutACredential;
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double;

use Erpify\Shared\Audit\Application\PeopleNamedByOrganization;
use Override;

/**
 * @internal
 */
final readonly class FixedPeopleNamedByOrganization implements PeopleNamedByOrganization
{
    /**
     * @param array<string, list<string>> $asResource
     * @param array<string, list<string>> $asActor
     */
    public function __construct(private array $asResource = [], private array $asActor = [])
    {
    }

    #[Override]
    public function asResource(array $personTypes): array
    {
        return $this->asResource;
    }

    #[Override]
    public function asActor(): array
    {
        return $this->asActor;
    }
}

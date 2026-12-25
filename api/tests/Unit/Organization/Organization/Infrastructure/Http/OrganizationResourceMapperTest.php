<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Organization\Organization\Infrastructure\Http;

use DateTimeInterface;
use Erpify\Organization\Organization\Application\Resource\OrganizationResource;
use Erpify\Organization\Organization\Domain\Entity\Organization;
use Erpify\Organization\Organization\Infrastructure\Http\OrganizationResourceMapper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(OrganizationResourceMapper::class)]
#[CoversClass(OrganizationResource::class)]
final class OrganizationResourceMapperTest extends TestCase
{
    private const string ID = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50';

    public function testTheProfileStatesWhatTheAggregateHoldsAndNothingElse(): void
    {
        $organization = Organization::provision(self::ID, 'ACME Corp');

        $resource = (new OrganizationResourceMapper())->toResource($organization);

        $this->assertSame(
            [
                'id' => self::ID,
                'name' => 'ACME Corp',
                'createdAt' => $organization->getCreatedAt()->format(DateTimeInterface::ATOM),
                'updatedAt' => $organization->getUpdatedAt()->format(DateTimeInterface::ATOM),
            ],
            \get_object_vars($resource),
        );
    }
}

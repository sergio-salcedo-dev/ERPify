<?php

declare(strict_types=1);

namespace Erpify\Organization\Organization\Infrastructure\Http;

use DateTimeInterface;
use Erpify\Organization\Organization\Application\Resource\OrganizationResource;
use Erpify\Organization\Organization\Domain\Entity\Organization;
use LogicException;

/**
 * Maps the {@see Organization} aggregate to the resource DTO that is actually serialized — the single place
 * that knows the profile's wire shape, so the aggregate never reaches the serializer.
 */
final readonly class OrganizationResourceMapper
{
    public function toResource(Organization $organization): OrganizationResource
    {
        return new OrganizationResource(
            $organization->getId()
                ?? throw new LogicException('Cannot map an Organization without an assigned id to a resource.'),
            $organization->name(),
            $organization->getCreatedAt()->format(DateTimeInterface::ATOM),
            $organization->getUpdatedAt()->format(DateTimeInterface::ATOM),
        );
    }
}

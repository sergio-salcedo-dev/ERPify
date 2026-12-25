<?php

declare(strict_types=1);

namespace Erpify\Organization\Organization\Application\Resource;

/**
 * Wire contract of the organization profile (`GET /organization`). Plain data: the serialized object is this
 * DTO, never the {@see \Erpify\Organization\Organization\Domain\Entity\Organization} aggregate. It states what
 * the aggregate holds and nothing more — timestamps are pre-formatted ATOM strings (the mapper owns the
 * format).
 */
final readonly class OrganizationResource
{
    public function __construct(
        public string $id,
        public string $name,
        public string $createdAt,
        public string $updatedAt,
    ) {
    }
}

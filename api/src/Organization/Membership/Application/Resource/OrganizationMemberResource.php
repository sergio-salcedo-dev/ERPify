<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Application\Resource;

use SensitiveParameter;

/**
 * Wire contract of one member in the organization's member list (`GET /organization/members`). Plain data:
 * the serialized object is this DTO, never the read model it is mapped from. `userId` is the identity the membership binds
 * — the id the users register addresses the same person by. `status` and `roles` carry the enum identity
 * value on the wire (`"ACTIVE"`, `["ADMIN"]`), never a translated label; `joinedAt` is the instant the
 * membership was granted, as an ATOM string.
 */
final readonly class OrganizationMemberResource
{
    /**
     * @param list<string> $roles
     */
    public function __construct(
        public string $userId,
        #[SensitiveParameter]
        public string $email,
        public string $status,
        public array $roles,
        public string $joinedAt,
    ) {
    }
}

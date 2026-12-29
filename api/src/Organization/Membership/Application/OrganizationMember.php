<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Application;

use DateTimeImmutable;
use SensitiveParameter;

/**
 * One member of an organization as the member list reads it: the membership's own facts — whom it binds,
 * with which roles and since when — composed with the identity's display data. A read model assembled per page by
 * {@see OrganizationMemberSearcher}, never persisted and never the aggregate.
 */
final readonly class OrganizationMember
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
        public DateTimeImmutable $joinedAt,
    ) {
    }
}

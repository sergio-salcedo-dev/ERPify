<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Application;

use Erpify\Organization\Membership\Domain\Enum\MembershipStatus;

/**
 * One of the memberships of a person, as that person sees it.
 */
final readonly class HeldMembership
{
    public function __construct(
        public string $id,
        public string $organizationId,
        public string $organizationName,
        public MembershipStatus $status,
    ) {
    }

    public function isActive(): bool
    {
        return MembershipStatus::ACTIVE === $this->status;
    }

    public function isOf(string $organizationId): bool
    {
        return 0 === \strcasecmp($this->organizationId, $organizationId);
    }
}

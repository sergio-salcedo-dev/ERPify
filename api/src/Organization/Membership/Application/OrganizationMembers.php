<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Application;

use Erpify\Organization\Membership\Domain\Repository\MembershipRepository;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Tenancy\Application\TenantNotInContext;

/**
 * Published read use case for who belongs to the organization the unit of work acts for. Other contexts hold people,
 * who belong to no organization by themselves, and ask here which of them this one may see.
 *
 * It takes no organization: the answer is about the one in context, so no caller can ask about another.
 */
final readonly class OrganizationMembers
{
    public function __construct(
        private MembershipRepository $memberships,
        private TenantContext $tenant,
    ) {
    }

    /**
     * @throws TenantNotInContext when the unit of work acts for no organization
     */
    public function include(string $userId): bool
    {
        return $this->memberships->includes($this->tenant->organizationId(), $userId);
    }

    /**
     * Whether the person is a member of another organization as well, or instead.
     *
     * @throws TenantNotInContext when the unit of work acts for no organization
     */
    public function belongsElsewhere(string $userId): bool
    {
        $here = \strtolower($this->tenant->organizationId());

        return [] !== \array_diff(\array_keys($this->memberships->standingsOf($userId)), [$here]);
    }
}

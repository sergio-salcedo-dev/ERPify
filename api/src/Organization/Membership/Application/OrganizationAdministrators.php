<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Application;

use Erpify\Organization\Membership\Domain\MembershipStanding;
use Erpify\Organization\Membership\Domain\Repository\MembershipRepository;
use Erpify\Organization\Organization\Domain\Repository\OrganizationRepository;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Tenancy\Application\TenantNotInContext;

/**
 * Published read use case for who administers the organization the unit of work acts for.
 *
 * It answers about memberships: an administrator whose account is not in service is still listed, because only the
 * context that owns accounts knows. That context narrows the answer.
 */
final readonly class OrganizationAdministrators
{
    public function __construct(
        private MembershipRepository $memberships,
        private OrganizationRepository $organizations,
        private TenantContext $tenant,
    ) {
    }

    /**
     * The one lock of "who administers this organization", held until the transaction ends. Every act that can take an
     * administrator away holds it before it reads {@see ids()}, so two of them never both find the other's still there.
     * It is a row of its own and not the administrators' rows: a set of rows has to be locked in one agreed order, and
     * somebody who joins it is in nobody's set.
     *
     * @throws TenantNotInContext when the unit of work acts for no organization
     */
    public function hold(): void
    {
        $this->organizations->hold($this->tenant->organizationId());
    }

    /**
     * @throws TenantNotInContext when the unit of work acts for no organization
     *
     * @return list<string> in id order
     */
    public function ids(): array
    {
        return $this->memberships->administratorsOf($this->tenant->organizationId());
    }

    /**
     * Whether the person holds `ADMIN` in any organization, the one in context or not, suspended there or not.
     */
    public function includeAnywhere(string $userId): bool
    {
        return \array_any(
            $this->memberships->standingsOf($userId),
            static fn (MembershipStanding $standing): bool => $standing->holdsAdministration(),
        );
    }
}

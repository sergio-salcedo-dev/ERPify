<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Application;

use Erpify\Iam\Identity\Application\Directory\IdentitySummaries;
use Erpify\Iam\Identity\Application\Directory\IdentitySummary;
use Erpify\Organization\Membership\Application\Query\SearchOrganizationMembersQuery;
use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Organization\Membership\Domain\Repository\OrganizationMemberSearchRepository;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Search\Domain\Page;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Tenancy\Application\TenantNotInContext;

/**
 * Read-side handler for {@see SearchOrganizationMembersQuery}. It pages the memberships of the
 * organization in context — this context's own rows, in this context's own order — and then asks the identity context,
 * once per page, for the display data of the people those memberships bind. It is the only collaborator that
 * consumes the published {@see IdentitySummaries} port, so the cross-context surface is one import.
 *
 * The status is one word for two facts, the reading the user register shows: the account's own while it is anything but
 * active, and what this organization decided about the person otherwise.
 *
 * A membership whose identity the port does not return is left out of the page. Such a row is a reference to
 * a person who no longer exists — an erasure not yet reconciled, which the privacy reconciler reports — and
 * not a member to show. The page may therefore hold fewer rows than the limit while a next page exists: the
 * navigation is the membership page's, untouched, and only the items are narrowed.
 */
final readonly class OrganizationMemberSearcher
{
    private const string ACTIVE = 'ACTIVE';

    public function __construct(
        private OrganizationMemberSearchRepository $memberships,
        private IdentitySummaries $identities,
        private TenantContext $tenant,
    ) {
    }

    /**
     * @throws TenantNotInContext when the unit of work acts for no organization
     *
     * @return Page<OrganizationMember>
     */
    public function search(SearchOrganizationMembersQuery $query): Page
    {
        $page = $this->memberships->search(
            $this->tenant->organizationId(),
            $query->criteria,
        );

        $identities = $this->identities->forIds(
            \array_map(static fn (Membership $membership): string => $membership->userId(), $page->items),
        );

        $members = [];

        foreach ($page->items as $membership) {
            $identity = $identities[\strtolower($membership->userId())] ?? null;

            if ($identity instanceof IdentitySummary) {
                $standing = $membership->standing();

                $members[] = new OrganizationMember(
                    $identity->userId,
                    $identity->email,
                    self::ACTIVE === $identity->status ? $standing->status->value : $identity->status,
                    \array_map(static fn (Role $role): string => $role->value, $standing->roles),
                    $membership->getCreatedAt(),
                );
            }
        }

        return new Page($members, $page->hasNext, $page->hasPrev, $page->count, $page->nextCursor, $page->prevCursor);
    }
}

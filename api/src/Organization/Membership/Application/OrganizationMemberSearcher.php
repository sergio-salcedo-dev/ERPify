<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Application;

use Erpify\Iam\Identity\Application\Directory\IdentitySummaries;
use Erpify\Iam\Identity\Application\Directory\IdentitySummary;
use Erpify\Organization\Membership\Application\Query\SearchOrganizationMembersQuery;
use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Organization\Membership\Domain\Exception\CallerOrganizationNotFound;
use Erpify\Organization\Membership\Domain\Repository\OrganizationMemberSearchRepository;
use Erpify\Shared\Search\Domain\Page;

/**
 * Read-side handler for {@see SearchOrganizationMembersQuery}. It pages the memberships of the caller's
 * organization — this context's own rows, in this context's own order — and then asks the identity context,
 * once per page, for the display data of the people those memberships bind. It is the only collaborator that
 * consumes the published {@see IdentitySummaries} port, so the cross-context surface is one import.
 *
 * A membership whose identity the port does not return is left out of the page. Such a row is a reference to
 * a person who no longer exists — an erasure not yet reconciled, which the privacy reconciler reports — and
 * not a member to show. The page may therefore hold fewer rows than the limit while a next page exists: the
 * navigation is the membership page's, untouched, and only the items are narrowed.
 */
final readonly class OrganizationMemberSearcher
{
    public function __construct(
        private ResolveCallerOrganizationId $resolveCallerOrganizationId,
        private OrganizationMemberSearchRepository $memberships,
        private IdentitySummaries $identities,
    ) {
    }

    /**
     * @throws CallerOrganizationNotFound when the caller has no membership (404)
     *
     * @return Page<OrganizationMember>
     */
    public function search(SearchOrganizationMembersQuery $query): Page
    {
        $page = $this->memberships->search(
            $this->resolveCallerOrganizationId->of($query->callerId),
            $query->criteria,
        );

        $identities = $this->identities->forIds(
            \array_map(static fn (Membership $membership): string => $membership->userId(), $page->items),
        );

        $members = [];

        foreach ($page->items as $membership) {
            $identity = $identities[\strtolower($membership->userId())] ?? null;

            if ($identity instanceof IdentitySummary) {
                $members[] = new OrganizationMember(
                    $identity->userId,
                    $identity->email,
                    $identity->status,
                    $identity->roles,
                    $membership->getCreatedAt(),
                );
            }
        }

        return new Page($members, $page->hasNext, $page->hasPrev, $page->count, $page->nextCursor, $page->prevCursor);
    }
}

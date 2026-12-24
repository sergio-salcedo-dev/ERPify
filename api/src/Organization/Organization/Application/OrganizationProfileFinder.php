<?php

declare(strict_types=1);

namespace Erpify\Organization\Organization\Application;

use Erpify\Organization\Membership\Application\ResolveCallerOrganizationId;
use Erpify\Organization\Organization\Domain\Entity\Organization;
use Erpify\Organization\Organization\Domain\Repository\OrganizationRepository;
use LogicException;

/**
 * Read use case for the organization a user belongs to. The organization is resolved from the user's
 * membership — the authoritative user↔organization link — and never from
 * {@see OrganizationRepository::findTheOne()}: "the installation's organization" and "the caller's
 * organization" are the same row only while there is one, and a read that answered with the former would hand
 * every caller the same tenant the day there are two.
 */
final readonly class OrganizationProfileFinder
{
    public function __construct(
        private ResolveCallerOrganizationId $resolveCallerOrganizationId,
        private OrganizationRepository $organizations,
    ) {
    }

    /**
     * A caller with no membership is refused by the resolver with a 404; one resolving to several memberships
     * is refused rather than answered with either organization.
     *
     * @throws LogicException when the membership names an organization that does not exist — the foreign key
     *                        on `membership.organization_id` makes that a broken invariant, never an answer
     */
    public function ofMember(string $userId): Organization
    {
        $organizationId = $this->resolveCallerOrganizationId->of($userId);

        return $this->organizations->findById($organizationId)
            ?? throw new LogicException('A membership names an organization that does not exist.');
    }
}

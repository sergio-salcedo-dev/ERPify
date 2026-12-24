<?php

declare(strict_types=1);

namespace Erpify\Organization\Organization\Application;

use Erpify\Organization\Membership\Application\FindUserOrganizationId;
use Erpify\Organization\Organization\Domain\Entity\Organization;
use Erpify\Organization\Organization\Domain\Exception\OrganizationNotFound;
use Erpify\Organization\Organization\Domain\Repository\OrganizationRepository;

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
        private FindUserOrganizationId $findUserOrganizationId,
        private OrganizationRepository $organizations,
    ) {
    }

    /**
     * A user resolving to several memberships is refused by the membership seam itself rather than answered
     * with either organization.
     *
     * @throws OrganizationNotFound when the user has no membership, or it names no organization (404)
     */
    public function ofMember(string $userId): Organization
    {
        $organizationId = $this->findUserOrganizationId->of($userId) ?? throw OrganizationNotFound::forCaller();

        return $this->organizations->findById($organizationId) ?? throw OrganizationNotFound::forCaller();
    }
}

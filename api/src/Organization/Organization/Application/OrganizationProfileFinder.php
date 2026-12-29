<?php

declare(strict_types=1);

namespace Erpify\Organization\Organization\Application;

use Erpify\Organization\Organization\Domain\Entity\Organization;
use Erpify\Organization\Organization\Domain\Repository\OrganizationRepository;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Tenancy\Application\TenantNotInContext;
use LogicException;

/**
 * Read use case for the organization the caller works in: the one in context, which their session was admitted to, and
 * never the one {@see OrganizationRepository::findTheOne()} would give. "The installation's organization" and "the
 * caller's organization" are the same row only while there is one, and a read that answered with the former would hand
 * every caller the same tenant the day there are two.
 */
final readonly class OrganizationProfileFinder
{
    public function __construct(
        private OrganizationRepository $organizations,
        private TenantContext $tenant,
    ) {
    }

    /**
     * @throws TenantNotInContext when the unit of work acts for no organization
     * @throws LogicException     when the organization in context does not exist, which the foreign key on the
     *                            session that put it there makes a broken invariant and never an answer
     */
    public function current(): Organization
    {
        return $this->organizations->findById($this->tenant->organizationId())
            ?? throw new LogicException('The organization in context does not exist.');
    }
}

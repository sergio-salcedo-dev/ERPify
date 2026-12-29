<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Application;

use Erpify\Iam\Invitation\Domain\Repository\InvitationRepository;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Tenancy\Application\TenantNotInContext;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * Published read use case for whom the organization in context has invited. It takes no organization, so no caller can
 * ask about another's.
 */
final readonly class OrganizationInvitations
{
    public function __construct(
        private InvitationRepository $invitations,
        private TenantContext $tenant,
    ) {
    }

    /**
     * Whether the organization keeps an invitation to the person, whatever became of it.
     *
     * @throws TenantNotInContext when the unit of work acts for no organization
     */
    public function include(string $userId): bool
    {
        Uuid::ensure($userId);

        return $this->invitations->hasInvited($this->tenant->organizationId(), $userId);
    }
}

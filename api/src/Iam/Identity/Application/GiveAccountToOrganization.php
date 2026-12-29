<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Enum\IdentityStatus;
use Erpify\Iam\Identity\Domain\Exception\UserNotFound;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Organization\Membership\Application\GrantMembership;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Audit\Domain\AuditResource;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * Makes an account of no organization ({@see AccountsOfNoOrganization}) a member of the one in context, on the word of
 * an operator: which organization such a person belongs to is written nowhere, so nothing here infers it.
 *
 * The account is locked first, so the membership is not granted to a person an erasure is deleting, and the row of the
 * trail about them is not written after the erasure has gone over it. That row is an action of its own and not a grant
 * of roles: the person keeps the ones they had.
 */
final readonly class GiveAccountToOrganization
{
    private const string MEMBERSHIP_GRANTED_ACTION = 'USER_MEMBERSHIP_GRANTED';

    public function __construct(
        private UserRepository $users,
        private GrantMembership $grantMembership,
        private TransactionManager $transactions,
        private TenantContext $tenant,
        private AuditLogger $auditLogger,
    ) {
    }

    /**
     * @throws UserNotFound when no account has the id, or its invitation was withdrawn
     */
    public function give(string $userId): void
    {
        Uuid::ensure($userId);

        $this->transactions->transactional(function () use ($userId): void {
            $user = $this->users->findByIdForUpdate($userId);

            if (!$user instanceof User || IdentityStatus::REVOKED === $user->status()) {
                throw UserNotFound::withId($userId);
            }

            $this->grantMembership->grantIn($this->tenant->organizationId(), $userId);
            $this->recordGrant($userId);
        });
    }

    private function recordGrant(string $userId): void
    {
        $this->auditLogger->log(
            self::MEMBERSHIP_GRANTED_ACTION,
            AuditLevel::SECURITY,
            AuditResource::of(FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, $userId),
        );
    }
}

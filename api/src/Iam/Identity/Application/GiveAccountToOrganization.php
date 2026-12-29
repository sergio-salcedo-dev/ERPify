<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Enum\IdentityStatus;
use Erpify\Iam\Identity\Domain\Exception\UserNotFound;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Organization\Membership\Application\GrantMembership;
use Erpify\Organization\Membership\Application\OrganizationMembers;
use Erpify\Organization\Membership\Domain\Exception\UserAlreadyMember;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use InvalidArgumentException;

/**
 * Makes an account of no organization ({@see AccountsOfNoOrganization}) a member of the one in context, on the word of
 * an operator: which organization such a person belongs to is written nowhere, so nothing here infers it.
 *
 * The account is locked first, so the membership is not granted to a person an erasure is deleting, and the row of the
 * trail about them is not written after the erasure has gone over it. That row is in the trail of the organization
 * given, and an action of its own that names the roles, because nobody inside the organization gave them. The operator
 * names them too: a person of no organization holds none, since a role is held in a membership. Somebody who belongs to
 * another organization is refused: that one joins this by an invitation they accept, not on the operator's word.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") one transaction over the account, its membership and its trail
 */
final readonly class GiveAccountToOrganization
{
    private const string MEMBERSHIP_GRANTED_ACTION = 'USER_MEMBERSHIP_GRANTED';

    public function __construct(
        private UserRepository $users,
        private GrantMembership $grantMembership,
        private OrganizationMembers $members,
        private TransactionManager $transactions,
        private TenantContext $tenant,
        private RecordIdentityAudit $audit,
    ) {
    }

    /**
     * @throws InvalidArgumentException when no role is named: a member with none can sign in and do nothing
     * @throws UserNotFound             when no account has the id, or its invitation was withdrawn
     * @throws UserAlreadyMember        when an organization has it, this one or another
     */
    public function give(string $userId, Role ...$roles): void
    {
        if ([] === $roles) {
            throw new InvalidArgumentException('Name at least one role.');
        }

        Uuid::ensure($userId);

        $this->transactions->transactional(function () use ($userId, $roles): void {
            $user = $this->users->findByIdForUpdate($userId);

            if (!$user instanceof User || IdentityStatus::REVOKED === $user->status()) {
                throw UserNotFound::withId($userId);
            }

            if ($this->members->belongsElsewhere($userId)) {
                throw new UserAlreadyMember($userId);
            }

            $this->grantMembership->grantIn($this->tenant->organizationId(), $userId, ...$roles);
            $this->audit->record(self::MEMBERSHIP_GRANTED_ACTION, $userId, [
                'previous_roles' => [],
                'new_roles' => \array_values(\array_unique(\array_column($roles, 'value'))),
            ]);
        });
    }
}

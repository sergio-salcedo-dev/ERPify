<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Closure;
use Erpify\Iam\Identity\Domain\Email;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Enum\IdentityStatus;
use Erpify\Iam\Identity\Domain\Exception\AccountDeactivated;
use Erpify\Iam\Identity\Domain\Exception\InvalidCurrentPassword;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Organization\Membership\Application\GrantMembership;
use Erpify\Organization\Membership\Domain\Exception\UserAlreadyMember;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Audit\Domain\AuditResource;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Tenancy\Application\TenantContext;
use LogicException;
use SensitiveParameter;

/**
 * Makes the holder of an address a member of the organization in context, on the strength of an invitation they
 * accepted. It is the half of accepting that is about the person: who they are, whether they have an account, and what
 * the trail says of them.
 *
 * An address with no account, or with an identity that never had a credential, is a newcomer's: they set a password and
 * the identity is created or activated. Any other is an account, and nothing of it is written: the credential, the
 * status and the lock belong to the person and to their other organizations.
 *
 * Call it holding the address ({@see IdentityAddressLock}) and inside the transaction that retires the invitation. The
 * person's row is locked before anything is granted, for the reason {@see GrantMembership::grantIn()} gives, and before
 * the rows of the trail that name them, so an erasure in flight either finds those rows or leaves nobody to name.
 *
 * The rows of the trail carry the invitation, which until now was all the trail had.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") one unit over the account, its membership and its trail
 */
final readonly class JoinOrganization
{
    private const string JOINED_ACTION = 'USER_JOINED';

    private const string ROLES_GRANTED_ACTION = 'USER_ROLES_GRANTED';

    public function __construct(
        private UserRepository $users,
        private GrantMembership $grantMembership,
        private AuditLogger $auditLogger,
        private TransactionManager $transactions,
        private TenantContext $tenant,
    ) {
    }

    /**
     * Which account the address belongs to, or `null` when whoever holds it would be a newcomer. Read without a lock,
     * to know what to ask for: each of the acts below reads it again.
     *
     * @throws AccountDeactivated when the account was deactivated
     */
    public function accountOf(#[SensitiveParameter] Email $address): ?string
    {
        $user = $this->users->findByEmail($address);

        return $user instanceof User && $this->isAnAccount($user) ? $this->idOf($user) : null;
    }

    /**
     * @param string                    $personId     the id a person nobody knew is created with
     * @param Closure(): HashedPassword $hashPassword defers the derivation of the key, which then runs holding the
     *                                                address: a few milliseconds for whoever else waits for it
     *
     * @throws AccountDeactivated when the address has a deactivated account by now
     * @throws UserAlreadyMember  when the person belongs to the organization already
     *
     * @return string|null the id of the person who joined, or `null` when the address has an account by now
     */
    public function asNewcomer(
        #[SensitiveParameter]
        Email $address,
        string $personId,
        Closure $hashPassword,
        string $invitationId,
        Role ...$roles,
    ): ?string {
        return $this->transactions->transactional(
            function () use ($address, $personId, $hashPassword, $invitationId, $roles): ?string {
                $user = $this->users->findByEmailForUpdate($address);

                if ($user instanceof User && $this->isAnAccount($user)) {
                    return null;
                }

                $user?->activate($hashPassword());
                $user ??= User::register($personId, $address->toString(), $hashPassword());
                $this->users->save($user);

                return $this->admit($this->idOf($user), $invitationId, ...$roles);
            },
        );
    }

    /**
     * @throws AccountDeactivated     when the account was deactivated since
     * @throws InvalidCurrentPassword when the address is not that account's any more, the answer a wrong password gets
     * @throws UserAlreadyMember      when the person belongs to the organization already
     *
     * @return string the id of the person who joined
     */
    public function asAccount(
        #[SensitiveParameter]
        Email $address,
        string $accountId,
        string $invitationId,
        Role ...$roles,
    ): string {
        return $this->transactions->transactional(
            function () use ($address, $accountId, $invitationId, $roles): string {
                $user = $this->users->findByEmailForUpdate($address);

                if (!$user instanceof User || !$this->isAnAccount($user) || $accountId !== $this->idOf($user)) {
                    throw new InvalidCurrentPassword();
                }

                return $this->admit($accountId, $invitationId, ...$roles);
            },
        );
    }

    /** Call it holding the person's row, or having just created it. */
    private function admit(string $personId, string $invitationId, Role ...$roles): string
    {
        $this->grantMembership->grantIn($this->tenant->organizationId(), $personId, ...$roles);

        $this->auditLogger->log(
            self::JOINED_ACTION,
            AuditLevel::SECURITY,
            AuditResource::of(FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, $personId),
            ['invitation_id' => $invitationId],
        );
        $this->auditLogger->log(
            self::ROLES_GRANTED_ACTION,
            AuditLevel::SECURITY,
            AuditResource::of(FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, $personId),
            ['previous_roles' => [], 'new_roles' => \array_column($roles, 'value')],
        );

        return $personId;
    }

    /**
     * @throws AccountDeactivated
     */
    private function isAnAccount(User $user): bool
    {
        return match ($user->status()) {
            IdentityStatus::ACTIVE => true,
            IdentityStatus::INVITED, IdentityStatus::REVOKED => false,
            IdentityStatus::DEACTIVATED => throw new AccountDeactivated(),
        };
    }

    private function idOf(User $user): string
    {
        return $user->getId() ?? throw new LogicException('An identity must have an id.');
    }
}

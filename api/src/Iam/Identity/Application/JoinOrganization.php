<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Closure;
use Erpify\Iam\Identity\Domain\Email;
use Erpify\Iam\Identity\Domain\Entity\User;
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
use Erpify\Shared\Uuid\Domain\Uuid;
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
 * The rows of the trail carry the invitation, which is what ties them to whoever sent it.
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
     */
    public function accountOf(#[SensitiveParameter] Email $address): ?string
    {
        $user = $this->users->findByEmail($address);

        return $user instanceof User && $user->isActive() ? $this->idOf($user) : null;
    }

    /**
     * @param Closure(): HashedPassword $hashPassword defers the derivation of the key, which then runs holding the
     *                                                address: a few milliseconds for whoever else waits for it
     *
     * @throws UserAlreadyMember when the person belongs to the organization already
     *
     * @return SecondStep|null that who joined owes no second step, with the password they chose, or `null` when the
     *                         address has an account by now
     */
    public function asNewcomer(
        #[SensitiveParameter]
        Email $address,
        Closure $hashPassword,
        string $invitationId,
        Role ...$roles,
    ): ?SecondStep {
        return $this->transactions->transactional(
            function () use ($address, $hashPassword, $invitationId, $roles): ?SecondStep {
                $user = $this->users->findByEmailForUpdate($address);

                if ($user instanceof User && $user->isActive()) {
                    return null;
                }

                $password = $hashPassword();
                $user?->activate($password);
                $user ??= User::register(Uuid::generate(), $address->toString(), $password);
                $this->users->save($user);
                $this->admit($this->idOf($user), $invitationId, ...$roles);

                // Whoever has just set a first password holds no factor.
                return SecondStep::notRequired($this->idOf($user))->behind($password);
            },
        );
    }

    /**
     * @param SecondStep $proven the account, and the password it proved
     *
     * @throws InvalidCurrentPassword when the address is no longer that account's, or its password was replaced since
     *                                it was proven: the answer a wrong password gets
     * @throws UserAlreadyMember      when the person belongs to the organization already
     */
    public function asAccount(
        #[SensitiveParameter]
        Email $address,
        SecondStep $proven,
        string $invitationId,
        Role ...$roles,
    ): void {
        $this->transactions->transactional(
            function () use ($address, $proven, $invitationId, $roles): void {
                $user = $this->users->findByEmailForUpdate($address);

                if (!$user instanceof User || !$user->isActive() || !$proven->concerns($this->idOf($user))) {
                    throw new InvalidCurrentPassword();
                }

                $user->ensurePasswordIsStill($proven->password ?? throw new InvalidCurrentPassword());
                $this->admit($this->idOf($user), $invitationId, ...$roles);
            },
        );
    }

    /** Call it holding the person's row, or having just created it. */
    private function admit(string $personId, string $invitationId, Role ...$roles): void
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
    }

    private function idOf(User $user): string
    {
        return $user->getId() ?? throw new LogicException('An identity must have an id.');
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Exception\AdministrationNoLongerHeld;
use Erpify\Iam\Identity\Domain\Exception\LastActiveAdministratorProtected;
use Erpify\Iam\Identity\Domain\Exception\SelfRoleChangeForbidden;
use Erpify\Iam\Identity\Domain\Exception\UserNotFound;
use Erpify\Iam\Identity\Domain\Repository\ActiveAdministratorDirectory;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Organization\Membership\Application\ChangeMembership;
use Erpify\Organization\Membership\Domain\Exception\NotAMember;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Audit\Application\ActorContextFactory;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Audit\Domain\AuditResource;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * Replaces the roles a person holds in the organization in context — an assignment of the whole set, never a
 * grant/revoke delta.
 *
 * The roles are the membership's, written by the context that owns it ({@see ChangeMembership}). What is decided here
 * is what that context cannot know: whether the caller is the person, whether an administrator whose account works is
 * left, and what the compliance trail says of it.
 *
 * It mirrors the pipeline of {@see ChangeUserStatus} (ensure the id, then hold-guard-change inside one transaction,
 * then tear sessions down post-commit) and diverges from it in exactly two places, both because roles are not a
 * lifecycle:
 *
 * 1. The "keep ≥1 active ADMIN" guard is CONDITIONAL. A suspension always pulls its subject out of the active-admin
 *    pool. A role change only threatens the invariant when it demotes an active administrator, so asking
 *    unconditionally would refuse a legitimate `[ADMIN] -> [ADMIN, EDITOR]` on the only administrator — who is not
 *    leaving the pool at all. The organization's lock is taken on every path all the same, because which path this is
 *    can only be read behind the locks, and that one comes first. The identity and the membership are then held and
 *    re-read, so both decisions below — whether the set already matches, and whether this demotes an active
 *    administrator — read committed state. Without it a change that looks harmless against a stale read (the target
 *    was not an administrator when it was loaded) would overwrite an ADMIN granted meanwhile, and consult nothing,
 *    because the whole set is assigned rather than a delta.
 * 2. Re-sending the set a person already holds is a legitimate no-op, not a conflict: the role set is not
 *    unidirectional the way a lifecycle is. It short-circuits before mutating, so a redundant save
 *    neither writes, nor emits an event, nor — the reason this matters — tears down live sessions.
 *
 * **An administrator may never change their own roles.** The refusal reads the trusted actor from
 * {@see ActorContextFactory} and runs before the transaction opens, so a self-targeted call touches no row and
 * takes no lock — whatever set it asks for, a widening or a redundant re-send included. Its `security` audit row is
 * written on the way out, never here, by the exception listener matching
 * {@see \Erpify\Iam\Identity\Domain\Exception\SelfTargetedActForbidden}. The reason is the teardown below: it
 * revokes the target's sessions here after the commit without re-checking that the caller's own session is still
 * alive, so a self-targeted change fired by a stolen administrator session that was admitted before a
 * recovery-secret redemption evicted it would revoke the session that redemption has just established. Nothing a
 * self-targeted change could legitimately buy is worth that; another administrator makes it.
 *
 * The post-commit revoke is defence in depth here, not the only barrier: every request reads the roles of the
 * membership again, so a role taken away is gone on the next one whatever happened to the session. Swallowing a revoke
 * failure mirrors {@see CompletePasswordReset}: the role change already committed.
 *
 * Its object coupling sits above the default threshold, and deliberately stays there. The collaborators
 * are each inherent to one atomic act — hold, guard the administrator invariant, change, record the compliance
 * evidence, tear down sessions — and the three types the audit write speaks in
 * ({@see AuditLogger}, {@see AuditLevel}, {@see AuditResource}) are the seam's vocabulary, not extra
 * responsibilities. Splitting the audit call into its own collaborator for a single caller would buy the metric
 * and cost a reader the ability to see, in one place, that the demotion is recorded — which is precisely the
 * fact the erasure refusal depends on.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class ChangeUserRoles
{
    private const string ROLES_CHANGED_ACTION = 'USER_ROLES_CHANGED';

    public function __construct(
        private UserRepository $users,
        private ChangeMembership $changeMembership,
        private ActiveAdministratorDirectory $administrators,
        private RevokeSessionsBestEffort $revokeSessions,
        private AuditLogger $auditLogger,
        private TransactionManager $transactionManager,
        private ActorContextFactory $actorContext,
        private AdministrationLock $administrationLock,
    ) {
    }

    /**
     * @throws AdministrationNoLongerHeld       when the acting person no longer administers the organization (403)
     * @throws SelfRoleChangeForbidden          when the acting administrator targets their own identity (409)
     * @throws LastActiveAdministratorProtected when demoting the last active administrator (409)
     * @throws NotAMember                       when the person is no member of the organization in context (409)
     * @throws UserNotFound                     when the id resolves to no identity (404)
     */
    public function run(string $userId, Role ...$roles): void
    {
        $this->replace($userId, static fn (): array => \array_values($roles));
    }

    /**
     * Takes ADMIN away and leaves whatever else the person holds, read behind the locks so that a role given meanwhile
     * is not lost. A member always holds one, so whoever was an administrator and nothing more is left the least there
     * is, which is also what an invitation gives when it names none.
     *
     * @throws AdministrationNoLongerHeld       as {@see run()}
     * @throws SelfRoleChangeForbidden          as {@see run()}
     * @throws LastActiveAdministratorProtected as {@see run()}
     * @throws NotAMember                       as {@see run()}
     * @throws UserNotFound                     as {@see run()}
     *
     * @return list<Role>|null what the person holds now; `null` when they were no administrator and nothing was changed
     */
    public function demote(string $userId): ?array
    {
        return $this->replace($userId, static function (Role ...$held): array {
            $others = \array_values(\array_filter($held, static fn (Role $role): bool => Role::ADMIN !== $role));

            return [] === $others && [] !== $held ? [Role::VIEWER] : $others;
        });
    }

    /**
     * @param callable(Role...): list<Role> $chosen what the person is to hold, told what they hold
     *
     * @return list<Role>|null what they hold now; `null` when it was that already
     */
    private function replace(string $userId, callable $chosen): ?array
    {
        Uuid::ensure($userId);

        if ($this->actorContext->current()->isUser($userId)) {
            throw SelfRoleChangeForbidden::forActor($userId);
        }

        $replaced = $this->transactionManager->transactional(
            function () use ($userId, $chosen): ?array {
                $this->administrationLock->take();

                $user = $this->users->findByIdForUpdate($userId) ?? throw UserNotFound::withId($userId);
                $standing = $this->changeMembership->standingForUpdate($userId) ?? throw new NotAMember($userId);

                $roles = $chosen(...$standing->roles);
                $held = $this->canonical($standing->roles);
                $assigned = $this->canonical($roles);

                if ($held === $assigned) {
                    return null;
                }

                if (
                    $user->isActive()
                    && $standing->administers()
                    && !\in_array(Role::ADMIN, $roles, true)
                    && !$this->administrators->survivesRemovalOf($userId)
                ) {
                    throw LastActiveAdministratorProtected::forUser($userId);
                }

                $this->changeMembership->assignRoles($userId, ...$roles);
                $this->auditRoleChange($userId, $held, $assigned);

                return $roles;
            },
        );

        if (null !== $replaced) {
            $this->revokeSessions->revokeInOrganization($userId);
        }

        return $replaced;
    }

    /**
     * One spelling per set, so neither the order the console sends its checkboxes in nor a duplicated value makes a
     * redundant request look like a change.
     *
     * @param array<Role> $roles
     *
     * @return list<string>
     */
    private function canonical(array $roles): array
    {
        $values = \array_values(\array_unique(
            \array_map(static fn (Role $role): string => $role->value, $roles),
        ));
        \sort($values);

        return $values;
    }

    /**
     * The one thing about an identity that reaches the compliance trail. `User` deliberately stays out of the
     * write-capture CDC — a field-level diff of it would carry `password_hash` into an append-only store — so
     * without this explicit row a role change would leave no attributable evidence anywhere: the generic
     * access hook only audits `GET`, and the `event_store` entry records that roles changed, never by whom.
     *
     * That gap is load-bearing, not cosmetic: erasure refuses a subject still carrying `ADMIN` precisely so the
     * demotion is recorded first, which is only true if the demotion writes this row. It is written at
     * `SECURITY`, so it lands before the response is sent and is never swallowed. The subject rides in the
     * resource columns and the metadata carries only the role sets — no credential, no email, no diff of the
     * aggregate.
     *
     * The resource type is reached through {@see FulfilIdentityErasure}'s own constant rather than spelled
     * here, and that is not a style choice: the type denotes a natural person, so the file declaring its
     * literal is the file the audit-resource registry names as obliged to erase it. A second spelling of it in
     * `src` would put this class forward as a second erasure owner it cannot be.
     *
     * @param list<string> $held
     * @param list<string> $assigned
     */
    private function auditRoleChange(string $userId, array $held, array $assigned): void
    {
        $this->auditLogger->log(
            self::ROLES_CHANGED_ACTION,
            AuditLevel::SECURITY,
            AuditResource::of(FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, $userId),
            ['previous_roles' => $held, 'new_roles' => $assigned],
        );
    }
}

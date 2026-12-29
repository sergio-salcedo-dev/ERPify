<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Exception\AccountNotManageable;
use Erpify\Iam\Identity\Domain\Exception\AdministrationNoLongerHeld;
use Erpify\Iam\Identity\Domain\Exception\InvalidIdentityTransition;
use Erpify\Iam\Identity\Domain\Exception\LastActiveAdministratorProtected;
use Erpify\Iam\Identity\Domain\Exception\SelfStatusChangeForbidden;
use Erpify\Iam\Identity\Domain\Exception\UserNotFound;
use Erpify\Iam\Identity\Domain\Repository\ActiveAdministratorDirectory;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Organization\Membership\Application\ChangeMembership;
use Erpify\Shared\Audit\Application\ActorContextFactory;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Audit\Domain\AuditResource;
use Erpify\Shared\Event\Domain\EventBus;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * Stops a person from working, or lets them again: `suspend` and `reinstate` in the organization in context, by way of
 * their membership of it, and `deactivate` for the whole account, for good.
 *
 * The three answer the one question an administrator asks and share its two rules, so they are one use case although
 * they write two aggregates of two contexts. What a suspension writes, and the fact it records, stay with the context
 * that owns memberships ({@see ChangeMembership}).
 *
 * The "keep ≥1 active ADMIN" invariant is a cross-aggregate rule neither aggregate can know about, so it is enforced
 * here for the two acts that can break it. The guard runs inside the write transaction behind the organization's own
 * lock ({@see ActiveAdministratorDirectory::lockAdministration()}), so two concurrent last-two-admin acts serialize
 * instead of both passing a stale reading and draining every administrator: the loser re-reads the committed state and
 * is rejected before it mutates. Persist and publish commit in that same transaction, so the aggregate, its event-store
 * rows and the outbox land atomically.
 *
 * That lock protects the invariant, not the target, so the identity is read through
 * {@see UserRepository::findByIdForUpdate()}, which locks and refreshes it, and the membership after it: each state
 * machine decides against committed state rather than a snapshot a rival transaction has already superseded. The order
 * is organization, identity, membership, for everybody. {@see AdministrationLock} takes the first one and refuses an
 * administrator who stopped being one while the request was on its way; lifting a suspension asks it too, because it
 * hands authority back.
 *
 * Suspending or reinstating somebody asks that their account be in service. A person who never accepted or whose
 * account is retired is shown as that and refused as that, and a suspension nobody could see would be waiting for them.
 *
 * Each act leaves a row in the trail naming who did it and to whom, in the same transaction: the events of the
 * membership and of the account say that it happened and never by whom.
 *
 * Whoever is stopped then loses their live sessions, those of this organization when suspended and every one when
 * deactivated ({@see RevokeSessionsBestEffort}, post-commit, best-effort).
 * Swallowing a revoke failure (logged for ops) mirrors {@see CompletePasswordReset}: the change already committed, and
 * every request asks again whether the account and the membership are active, so a session that survived opens nothing.
 *
 * **An administrator may never do any of it to themselves.** The refusal reads the trusted actor from
 * {@see ActorContextFactory} and runs before the transaction opens, so a self-targeted call touches no row and
 * takes no lock. That teardown revokes sessions of the target without re-checking the caller's own
 * session, so a self-targeted suspension fired by a stolen administrator session admitted before a
 * recovery-secret redemption evicted it would sign out the session that redemption has just established. Nobody
 * suspended can call this either, so no legitimate self-targeted act is lost.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the refusals it declares are its published failure vocabulary; the
 *                                                   rest are the ports of one atomic act
 */
final readonly class ChangeUserStatus
{
    private const string SUSPENDED_ACTION = 'USER_SUSPENDED';

    private const string REINSTATED_ACTION = 'USER_REINSTATED';

    private const string DEACTIVATED_ACTION = 'USER_DEACTIVATED';

    public function __construct(
        private UserRepository $users,
        private ChangeMembership $changeMembership,
        private ActiveAdministratorDirectory $administrators,
        private AccountActPolicy $accountActs,
        private RevokeSessionsBestEffort $revokeSessions,
        private EventBus $eventBus,
        private AuditLogger $auditLogger,
        private TransactionManager $transactionManager,
        private ActorContextFactory $actorContext,
        private AdministrationLock $administrationLock,
        private AdministeredOrganizations $administered,
    ) {
    }

    /**
     * @throws AdministrationNoLongerHeld       when the acting person no longer administers the organization (403)
     * @throws SelfStatusChangeForbidden        when the acting administrator targets their own identity (409)
     * @throws LastActiveAdministratorProtected when this is the last active administrator (409)
     * @throws InvalidIdentityTransition        when the account is not in service (409)
     * @throws UserNotFound                     when the id resolves to no identity (404)
     */
    public function suspend(string $userId): void
    {
        $this->refuseSelf($userId);

        $this->transactionManager->transactional(function () use ($userId): void {
            $this->administrationLock->take();
            $user = $this->users->findByIdForUpdate($userId) ?? throw UserNotFound::withId($userId);
            $this->ensureInService($user);
            $this->ensureAdministratorsSurvive($userId);
            $this->changeMembership->suspend($userId);
            $this->audit(self::SUSPENDED_ACTION, $userId);
        });

        $this->revokeSessions->revokeInOrganization($userId);
    }

    /**
     * @throws AdministrationNoLongerHeld when the acting person no longer administers the organization (403)
     * @throws SelfStatusChangeForbidden  when the acting administrator targets their own identity (409)
     * @throws InvalidIdentityTransition  when the account is not in service (409)
     * @throws UserNotFound               when the id resolves to no identity (404)
     */
    public function reinstate(string $userId): void
    {
        $this->refuseSelf($userId);

        $this->transactionManager->transactional(function () use ($userId): void {
            $this->administrationLock->take();
            $user = $this->users->findByIdForUpdate($userId) ?? throw UserNotFound::withId($userId);
            $this->ensureInService($user);
            $this->changeMembership->reinstate($userId);
            $this->audit(self::REINSTATED_ACTION, $userId);
        });
    }

    /**
     * @throws AccountNotManageable             when the account is not only this organization's (409)
     * @throws AdministrationNoLongerHeld       when the acting person no longer administers the organization (403)
     * @throws SelfStatusChangeForbidden        when the acting administrator targets their own identity (409)
     * @throws LastActiveAdministratorProtected when an organization has no other active administrator (409)
     * @throws InvalidIdentityTransition        when the account is not in service (409)
     * @throws UserNotFound                     when the id resolves to nobody of the organization (404)
     */
    public function deactivate(string $userId): void
    {
        $this->refuseSelf($userId);

        $this->transactionManager->transactional(function () use ($userId): void {
            $held = $this->administered->hold($userId);
            $user = $this->users->findByIdForUpdate($userId) ?? throw UserNotFound::withId($userId);
            $this->accountActs->ensureSoleOrganization($userId);
            $this->administered->ensureSurvive($userId, $held);

            $user->deactivate();
            $this->users->save($user);
            $this->eventBus->publish(...$user->pullDomainEvents());
            $this->audit(self::DEACTIVATED_ACTION, $userId);
        });

        $this->revokeSessions->revoke($userId);
    }

    private function refuseSelf(string $userId): void
    {
        Uuid::ensure($userId);

        if ($this->actorContext->current()->isUser($userId)) {
            throw SelfStatusChangeForbidden::forActor($userId);
        }
    }

    private function ensureInService(User $user): void
    {
        if (!$user->isActive()) {
            throw InvalidIdentityTransition::notInService($user->status());
        }
    }

    private function ensureAdministratorsSurvive(string $userId): void
    {
        if (!$this->administrators->survivesRemovalOf($userId)) {
            throw LastActiveAdministratorProtected::forUser($userId);
        }
    }

    /**
     * The type is spelled by the file that erases it ({@see FulfilIdentityErasure}), and the person is only there.
     */
    private function audit(string $action, string $userId): void
    {
        $this->auditLogger->log(
            $action,
            AuditLevel::SECURITY,
            AuditResource::of(FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, $userId),
        );
    }
}

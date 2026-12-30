<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Exception\AccountNotManageable;
use Erpify\Iam\Identity\Domain\Exception\AdministrationNoLongerHeld;
use Erpify\Iam\Identity\Domain\Exception\SelfUnlockForbidden;
use Erpify\Iam\Identity\Domain\Exception\UserNotFound;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Shared\Audit\Application\ActorContextFactory;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Audit\Domain\AuditResource;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * Clears a persisted lockout on another identity — the administrative recovery lever: without it a per-identity
 * lockout ({@see \Erpify\Iam\Identity\Domain\Entity\User::recordFailedAttempt()}, ten attempts, fifteen
 * minutes) recovers only through a successful login or a completed password reset, both of
 * which an attacker who merely knows the target's email can hold shut indefinitely. This is the third
 * recovery edge, reachable only behind `users.unlock` rather than the target's own credential.
 *
 * Wraps {@see \Erpify\Iam\Identity\Domain\Entity\User::clearLockout()}, which already does the right thing —
 * idempotent, and already reporting whether it mutated anything. That return value is surfaced rather than
 * discarded: a caller invoking this against an identity that was never locked gets an honest "nothing to
 * clear" in the response, never a fabricated claim of recovery.
 *
 * The audit row is written whether or not the call mutated anything, and that is a deliberate departure from
 * {@see ChangeUserRoles}, which skips its compliance row on a redundant no-op. There the row records WHAT
 * changed, and a no-op changed nothing worth restating. Here the row records that the lever was INVOKED — by
 * whom, against whom, and whether the target was actually locked at the time — and that fact is unchanged by
 * the outcome: an administrator reaching for `users.unlock` against an account that turns out not to be locked
 * is exactly the kind of use this security-level trail exists to make reviewable (a colleague being probed for
 * lockout status is itself a signal worth keeping, not only a successful recovery).
 *
 * **An administrator may never unlock their own identity**, and the guard mirrors
 * {@see FulfilIdentityErasure::refuseSelfErasure()} deliberately: read the trusted actor from
 * {@see ActorContextFactory} — never the request body, which the caller controls — compare case-insensitively (RFC
 * 4122 hex), and refuse before the transaction opens, so a self-targeted call touches no row; its `security` audit
 * row is written on the way out, by the exception listener matching
 * {@see \Erpify\Iam\Identity\Domain\Exception\SelfTargetedActForbidden}, and no `ACCOUNT_UNLOCKED_BY_ADMIN` row is
 * written. The reason is not "a locked-out actor cannot make this request" (a locked-out session was never admitted
 * past the firewall in the first place, so that scenario cannot arise); it is that granting `users.unlock` over
 * one's own identity would make it a second, credential-independent path into an account — exactly the
 * authentication bypass the lockout exists to prevent, and precisely the failure mode the recovery channel's design
 * named as non-negotiable.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the identity, its unit of work, the trail, the actor and the
 * two refusals
 */
final readonly class UnlockUserAccount
{
    private const string UNLOCKED_ACTION = 'ACCOUNT_UNLOCKED_BY_ADMIN';

    public function __construct(
        private UserRepository $users,
        private AuditLogger $auditLogger,
        private ActorContextFactory $actorContext,
        private TransactionManager $transactionManager,
        private AccountActPolicy $accountActs,
    ) {
    }

    /**
     * @throws SelfUnlockForbidden        when the acting administrator targets their own identity (409)
     * @throws AdministrationNoLongerHeld when the acting person no longer administers the organization (403)
     * @throws AccountNotManageable       when the person is a member of another organization too (409)
     * @throws UserNotFound               when the id resolves to nobody of the organization (404)
     */
    public function run(string $userId): UnlockUserAccountResult
    {
        Uuid::ensure($userId);
        $this->refuseSelfUnlock($userId);

        return $this->transactionManager->transactional(function () use ($userId): UnlockUserAccountResult {
            $this->accountActs->ensureStillAdministering();
            $user = $this->users->findByIdForUpdate($userId) ?? throw UserNotFound::withId($userId);
            $this->accountActs->ensureIncluded($userId);

            $unlocked = $user->clearLockout();

            // Asked only when there is something to unlock: this act needs no password, so asking it of everybody would
            // tell whoever holds a session which people belong to another organization too.
            if ($unlocked) {
                $this->accountActs->ensureSoleOrganization($userId);
                $this->users->save($user);
            }

            $this->auditUnlock($userId, $unlocked);

            return new UnlockUserAccountResult($user, $unlocked);
        });
    }

    private function refuseSelfUnlock(string $userId): void
    {
        if ($this->actorContext->current()->isUser($userId)) {
            throw SelfUnlockForbidden::forActor($userId);
        }
    }

    private function auditUnlock(string $userId, bool $unlocked): void
    {
        $this->auditLogger->log(
            self::UNLOCKED_ACTION,
            AuditLevel::SECURITY,
            AuditResource::of(FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, $userId),
            ['unlocked' => $unlocked],
        );
    }
}

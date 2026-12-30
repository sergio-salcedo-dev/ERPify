<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Entity\OwedAdministratorAlert;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Domain\Enum\AdministratorAlertKind;
use Erpify\Iam\Identity\Domain\Exception\AccountNotManageable;
use Erpify\Iam\Identity\Domain\Exception\AdministrationNoLongerHeld;
use Erpify\Iam\Identity\Domain\Exception\LockedFactorResetUnconfirmed;
use Erpify\Iam\Identity\Domain\Exception\SecondFactorNotEnrolled;
use Erpify\Iam\Identity\Domain\Exception\SelfSecondFactorResetForbidden;
use Erpify\Iam\Identity\Domain\Exception\UserNotFound;
use Erpify\Iam\Identity\Domain\MailRecipient;
use Erpify\Iam\Identity\Domain\Repository\OwedAdministratorAlertRepository;
use Erpify\Iam\Identity\Domain\Repository\TotpFactorRepository;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Session\Application\RevokeAllSessions;
use Erpify\Organization\Membership\Application\FindMembershipStanding;
use Erpify\Shared\Audit\Application\ActorContextFactory;
use Erpify\Shared\Crypto\Application\Keystore;
use Erpify\Shared\Crypto\Domain\DestroyReason;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * Resets another identity's second factor: the factor's row — the sealed secret and every recovery code with it — is
 * deleted, its key destroyed, and every live session of the identity revoked, so the identity's next sign-in asks for
 * its password alone and its owner may enrol again. It is the way back for an owner who lost both the authenticator
 * and the recovery codes, and the one other lift of the second step's hard lock besides a recovery code (ADR
 * `two-step-verification.md` D6).
 *
 * **Two drivers, one rule each, and neither proof lives here.** The back-office route re-proves the CALLER's password
 * and code ({@see ProveActorPassword}) before it calls this, and the operator's command line calls it as the `system`
 * actor for the installation whose last administrator is the one locked out. A proof inside this use case would refuse
 * the command line or need a switch, and a switch is what a stolen session would look for (recovery ADR D11).
 *
 * **Never one's own factor**, refused from the trusted actor before the transaction opens, the
 * {@see UnlockUserAccount} pattern: turned on oneself, the reset would be the disable without a code of the factor.
 *
 * **One transaction, in the order every path that takes these rows agrees on**: the organization, when one of its
 * administrators asks, which is where it is asked again whether they still are; then the identity's row, then the
 * factor's, then the sessions ({@see RevokeAllSessions} takes them under the identity it finds held). Under those locks
 * it reads what the factor's row still owes its owner ({@see UntoldSecondStepFacts}), deletes the row, destroys the key
 * as {@see DestroyReason::CredentialRetired} — nobody was erased, so the subject-erasure reconciler leaves the
 * tombstone out (ADR D8) — revokes the sessions and records `SECOND_FACTOR_RESET`, and in each organization where the
 * person holds `ADMIN`, suspended or not, owes every other active administrator an alert of the reset
 * ({@see OwedAdministratorAlert}): the obligation commits with the act, so no fault after the commit can lose it, and
 * the maintenance tick delivers it — to the acting administrator too, since a caller whose session was stolen is the
 * one best placed to notice an act they did not make (owner, 2026-11-30). The revocation is inside rather than after
 * (owner, 2026-11-30): no credential changes, so no native re-check would sign a session out behind a failed revoke,
 * and a reset that cannot end the sessions does not happen. A factor that is pending or absent is no reset (409), as
 * the disable answers. **A locked factor is reset only when the caller confirms it** ({@see LockedFactorConfirmation},
 * owner, 2026-11-30), decided under the factor's row lock: somebody entered ten wrong codes behind the right password,
 * so the reset leaves the account to that password, and the owner's notice says so.
 *
 * **After the commit, best effort**, the owner is told that the factor was reset and the sessions ended, with what the
 * row still owed. A second-step lock nobody had told the other administrators about is not this act's to owe: the
 * refusal that locked owed it in a row of its own, which deleting the factor leaves in place. Nothing in any of these
 * mails is exercisable or names the account, and none can fail the reset.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the refusals it declares are its published failure vocabulary;
 *                                                   the rest are the ports of one atomic act and its notices
 */
final readonly class ResetSecondFactor
{
    private const string RESET_ACTION = 'SECOND_FACTOR_RESET';

    public function __construct(
        private UserRepository $users,
        private TotpFactorRepository $factors,
        private Keystore $keystore,
        private RevokeAllSessions $revokeAllSessions,
        private RecordIdentityAudit $audit,
        private ActorContextFactory $actorContext,
        private OwedAdministratorAlertRepository $administratorAlerts,
        private SendSecondStepNoticeEmailBestEffort $notices,
        private AccountActPolicy $accountActs,
        private FindMembershipStanding $memberships,
        private TransactionManager $transactionManager,
    ) {
    }

    /**
     * @throws SelfSecondFactorResetForbidden when the acting administrator targets their own identity (409)
     * @throws AdministrationNoLongerHeld     when the acting person no longer administers the organization (403)
     * @throws AccountNotManageable           when the person is a member of another organization too (409)
     * @throws SecondFactorNotEnrolled        when the identity holds no enabled factor (409)
     * @throws LockedFactorResetUnconfirmed   when the factor is locked and the reset was not confirmed (409)
     * @throws UserNotFound                   when the id resolves to nobody of the organization (404)
     */
    public function run(
        string $userId,
        LockedFactorConfirmation $lockedFactor = LockedFactorConfirmation::Withheld,
    ): void {
        Uuid::ensure($userId);
        $this->refuseSelfReset($userId);

        $outcome = $this->transactionManager->transactional(function () use ($userId, $lockedFactor): array {
            $this->accountActs->ensureStillAdministering();
            $user = $this->users->findByIdForUpdate($userId) ?? throw UserNotFound::withId($userId);
            $this->accountActs->ensureSoleOrganization($userId);
            $factor = $this->factors->findByUserIdForUpdate($userId);

            if (!$factor instanceof TotpFactor || !$factor->isEnabled()) {
                throw new SecondFactorNotEnrolled();
            }

            if ($factor->isSecondStepLocked() && LockedFactorConfirmation::Given !== $lockedFactor) {
                throw LockedFactorResetUnconfirmed::forIdentity($userId);
            }

            // Read under the factor's lock, before the row that holds them goes.
            $untold = UntoldSecondStepFacts::owedBy($factor);

            // The row first (the remove flushes), then the key, then the sessions, all in this transaction.
            $this->factors->remove($factor);
            $this->keystore->destroy(TotpSecretVault::scopeOf($factor->scopeId()), DestroyReason::CredentialRetired);
            $this->revokeAllSessions->revoke($userId);
            $this->audit->record(self::RESET_ACTION, $userId);

            foreach ($this->memberships->allOf($userId) as $organizationId => $standing) {
                if ($standing->holdsAdministration()) {
                    $this->administratorAlerts->owe(
                        OwedAdministratorAlert::owe(AdministratorAlertKind::FactorReset, $userId, $organizationId),
                    );
                }
            }

            return [new MailRecipient($userId, $user->email()), $untold];
        });

        [$owner, $untold] = $outcome;

        $this->notices->sendFactorResetNotice($owner, $untold);
    }

    private function refuseSelfReset(string $userId): void
    {
        if ($this->actorContext->current()->isUser($userId)) {
            throw SelfSecondFactorResetForbidden::forActor($userId);
        }
    }
}

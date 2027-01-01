<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Security;

use Doctrine\DBAL\Exception as DbalException;
use Erpify\Iam\Identity\Application\ChooseSignInOrganization;
use Erpify\Iam\Identity\Application\SecondStep;
use Erpify\Iam\Identity\Domain\Exception\AccountSuspended;
use Erpify\Iam\Identity\Domain\Exception\SecondStepRefused;
use Erpify\Iam\Identity\Domain\Repository\TotpFactorRepository;
use Erpify\Iam\Session\Application\StartSession;
use Erpify\Iam\Session\Domain\Entity\Session;
use Erpify\Iam\Session\Domain\Exception\SessionAdmissionUnresolvable;
use Erpify\Iam\Session\Domain\Exception\SessionStoreUnavailable;
use Erpify\Iam\Session\Domain\Exception\SessionSubjectNotAdmissible;
use Erpify\Iam\Session\Domain\SubjectAdmission;
use Erpify\Iam\Session\Infrastructure\Security\SessionAdmissionGate;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Throwable;

/**
 * Mints the server-side session once an identity is admitted. It listens on {@see LoginSuccessEvent} — which
 * the firewall dispatches only after admission and credential verification have both passed — so the session is
 * minted strictly post-admission, never for a rejected identity. This is the cross-sub-module orchestrator: it reads
 * the organization to work in from {@see ChooseSignInOrganization} and hands primitives to
 * {@see StartSession}, so the session subsystem stays unaware of `SecurityUser` and of `Organization`.
 *
 * Priority is below every built-in `LoginSuccessEvent` subscriber (the session-id `migrate` runs at 0), so the
 * `iamSessionId` written into the bag is set after the anti-fixation regeneration and survives it.
 * {@see LoginController} still answers 204 — minting neither couples to nor rewrites the login response.
 *
 * Fail-closed: if minting or the membership lookup throws, there is no live session, so the native cookie
 * is dropped explicitly (Symfony does not roll it back on its own) whatever the failure — "no `Session` row ⇒
 * no session". What the login then ANSWERS depends on what failed, because each answer tells the client and
 * the operator something different:
 *
 * - EVERY `Doctrine\DBAL\Exception` is the gate's own 503 `service-unavailable` — a lost connection and a
 *   malformed statement alike, by the convention `DoctrineSessionRepository::convertingStoreFailure()` applies
 *   to its own statements. The membership adapter raises DBAL untranslated, and so does the subject lock the
 *   minting takes outside the session repository, so it is translated here, where the session's vocabulary is;
 * - an identity with no membership is {@see SessionAdmissionUnresolvable} (500), a data gap no retry fixes. A sign-in
 *   by password never gets here: {@see SuspendedMemberLoginRefusalListener} refuses it before the password is read;
 * - a person suspended while the login was in flight is refused by the mint itself, under the
 *   identity's row lock, and answered 403 `account-suspended`. The firewall answers the
 *   same status with the uniform 401 when the write lands first, so this window is the one login path where a
 *   correct password draws a different answer — a race on an administrator's write, accepted as a residual
 *   rather than an oracle anyone can drive; one erased in that window keeps the mint's own uniform 401. The
 *   reason comes from the locked read, so nothing is re-read here. The re-authentication flows (accept, reset,
 *   redeem, change password) reach this listener too, so they answer the same way;
 * - an identity that holds an enabled second factor although no code of it was accepted for this login — one enabled
 *   concurrently after the gate decided "not required" — is refused with the uniform 401 a refused code gets, before
 *   any session is started. The check is a read, not a lock, so a factor enabled between it and the mint's commit is
 *   the residual: that window is the mint's own transaction;
 * - anything else — the session store's own 503, a broken membership invariant, a programming error —
 *   propagates as it was raised: relabelling the last two as an outage would invite a retry that cannot
 *   succeed.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") — it is the seam between the firewall, the identity's walls,
 * the membership read and the session context, and translates each of their failures into one answer; every
 * type it names is one of those participants rather than a dependency it could shed.
 */
#[AsEventListener(event: LoginSuccessEvent::class, priority: self::PRIORITY)]
final readonly class SessionMintingSuccessListener
{
    public const int PRIORITY = -128;

    /** The passport attribute that names the organization to open, for a sign-in that already answers which. */
    public const string ORGANIZATION_ATTRIBUTE = 'erpify.sign_in_organization';

    public function __construct(
        private StartSession $startSession,
        private ChooseSignInOrganization $organizations,
        private TotpFactorRepository $factors,
    ) {
    }

    public function __invoke(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();

        if (!$user instanceof SecurityUser) {
            return;
        }

        $userId = $user->id();

        if (null === $userId) {
            return;
        }

        $request = $event->getRequest();

        try {
            $this->ensureTheSecondStepStillHolds($event, $userId);

            $renewed = $this->sessionItRenews($request, $userId);
            $left = $renewed?->organizationId();
            $stated = $event->getPassport()->getAttribute(self::ORGANIZATION_ATTRIBUTE);
            $stated = \is_string($stated) ? $stated : null;
            $chosen = $this->organizations->choose($userId, $stated ?? $left)
                ?? throw SessionAdmissionUnresolvable::noOrganization();
            $device = UserAgentDeviceLabel::fromUserAgent($request->headers->get('User-Agent'));

            // Renewing a session answers nothing, so a question that was open stays open. A stated one answers it.
            $choiceOwed = $chosen->isAGuess || (null === $stated && true === $renewed?->isChoiceOwed());

            $opened = $this->startSession->start(
                $userId,
                $chosen->id,
                $user->getPassword(),
                $device,
                $request->getClientIp(),
                $choiceOwed,
            );
        } catch (Throwable $throwable) {
            $request->getSession()->invalidate();

            throw $this->answerFor($throwable);
        }

        if (null === $left || 0 === \strcasecmp($left, $chosen->id)) {
            SessionTagHeader::announce($request, $opened);
        }
    }

    /**
     * The browser may be signed in as somebody else: a link opened on a computer that is not one's own. Where that
     * person works, and what they were asked, says nothing about this one.
     */
    private function sessionItRenews(Request $request, string $userId): ?Session
    {
        $admitted = SessionAdmissionGate::admittedSession($request);

        return $admitted?->userId() === $userId ? $admitted : null;
    }

    /**
     * The second step was decided before this listener ran ({@see SecondStepLoginGate}), and a factor can be enabled
     * between the two. A login whose code was accepted passes; any other — "not required", or no statement at all —
     * is refused when the identity holds an enabled factor now, the answer a refused code gets.
     *
     * @throws SecondStepRefused when the identity holds an enabled factor and no code of it was accepted for this login
     */
    private function ensureTheSecondStepStillHolds(LoginSuccessEvent $event, string $userId): void
    {
        $statement = $event->getPassport()->getAttribute(SecondStepLoginGate::PROOF_ATTRIBUTE);

        if ($statement instanceof SecondStep && $statement->codeAccepted && $statement->concerns($userId)) {
            return;
        }

        if ($this->factors->hasEnabledFactor($userId)) {
            throw new SecondStepRefused();
        }
    }

    private function answerFor(Throwable $throwable): Throwable
    {
        if ($throwable instanceof DbalException) {
            return SessionStoreUnavailable::storeUnreachable($throwable);
        }

        if (!$throwable instanceof SessionSubjectNotAdmissible) {
            return $throwable;
        }

        return match ($throwable->reason()) {
            SubjectAdmission::Suspended => new AccountSuspended(),
            SubjectAdmission::Gone, SubjectAdmission::PasswordReplaced, SubjectAdmission::Admissible => $throwable,
        };
    }
}

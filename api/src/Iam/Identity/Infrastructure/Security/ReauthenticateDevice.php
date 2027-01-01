<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Security;

use Erpify\Iam\Identity\Application\SecondStep;
use Erpify\Iam\Identity\Domain\Email;
use Erpify\Iam\Identity\Domain\Exception\AccountSuspended;
use Erpify\Iam\Identity\Domain\Repository\TotpFactorRepository;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use LogicException;
use SensitiveParameter;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Signs the calling device back in after its credential was replaced, having first re-read the aggregate and
 * confirmed the identity may still be admitted.
 *
 * `Security::login()` runs `checkPreAuth` explicitly, so every status wall fires on this path too, but as a raw
 * security exception rather than the domain wall these callers owe: each of them has proven identity by a
 * second factor, so a walled identity is told so rather than handed an unmapped
 * refusal. `ensureActive()` runs first on the same aggregate the security adapter is built from, which
 * is why `checkPreAuth` can never refuse what it admitted. It also re-reads the row: what does fire on this path
 * is the session-minting listener, and `SessionAdmissionGate` reads the session row and never the identity's status, so
 * nothing after it would refuse a session of an identity that is not in service.
 *
 * The lockout is not re-applied here, and that is deliberate: it is refused by
 * {@see LockedIdentityLoginRefusalListener} on the passport event this programmatic path never dispatches, and
 * every caller that can meet one relieves it around this call (re-proving the current secret, or consuming a
 * single-use link, is stronger evidence than the lock summarises), while the ones that cannot consume a token
 * already proving control of the mailbox. Applying it here would refuse identities those flows just relieved —
 * the redemption most sharply, since it clears the lockout AFTER this call rather than before.
 *
 * The window is not uniform across callers, and the difference is worth naming. Three of them — change
 * password, complete reset, accept invitation — revoke sessions and then send a security notice on an
 * unrouted, blocking SMTP path before they get here, so the identity has been re-read many milliseconds
 * later than it was checked. The fourth, redeeming a recovery secret, reaches this method immediately after
 * an unlocked `ensureActive()`, with no teardown and no mail in between; what stands in for that width is
 * this method's own re-read plus the redemption's compensating session revoke, which undoes the login when
 * the locked pass refuses the consumption.
 *
 * This is deliberately blind to the flow that calls it. Five of them reach it, and the moment it learns
 * which is which, it stops being one policy in one place and becomes the divergence it exists to prevent.
 *
 * **Every caller states what the second step concluded** ({@see SecondStep}), and the statement travels into the
 * login as a passport attribute, where {@see SecondStepLoginGate} admits a programmatic login only behind one that
 * names the identity being signed in. Here it is checked twice before any login is attempted, failing closed: a
 * statement about another identity is refused, and so is a "not required" statement for an identity whose factor
 * is enabled — the backstop against a caller that forgot to ask, or a factor enabled since it asked. The refusal is
 * a raw logic error, contained at `critical` by {@see ReauthenticateDeviceBestEffort} for the callers that reach
 * this after their commit, because no truthful answer can be given for a request that already succeeded.
 */
final readonly class ReauthenticateDevice
{
    private const string FIREWALL = 'main';

    public function __construct(
        private UserRepository $users,
        private TotpFactorRepository $factors,
        private Security $security,
    ) {
    }

    /**
     * @param string|null $organizationId the organization the person has just joined, to sign them in to that one and
     *                                    ask nothing; `null` leaves it to the choice every sign-in makes
     *
     * @throws AccountSuspended when the organization the person signs in to suspended them
     * @throws LogicException   when the identity is gone, or the second step's statement does not cover it
     */
    public function reauthenticate(
        #[SensitiveParameter]
        string $emailIdentifier,
        SecondStep $secondStep,
        ?string $organizationId = null,
    ): void {
        $user = $this->users->findByEmail(Email::stored($emailIdentifier))
            // Reached only if the row vanished between a committed credential change and this line, which is
            // an orchestration fault rather than a user path: fail closed instead of minting a session for an
            // identity nobody can vouch for.
            ?? throw new LogicException('The identity whose credential was just replaced no longer exists.');

        $user->ensureActive();

        $userId = $user->getId() ?? throw new LogicException('A persisted identity must have an id.');

        if (!$secondStep->concerns($userId)) {
            throw new LogicException('The second step was proven for another identity than the one signing in.');
        }

        if (!$secondStep->codeAccepted && $this->factors->hasEnabledFactor($userId)) {
            throw new LogicException('An identity with an enabled second factor cannot sign in without its code.');
        }

        $password = $secondStep->password
            ?? throw new LogicException('A sign-in must say which password it rests on.');

        // The security adapter is built from the aggregate already in hand rather than re-resolved through
        // the user provider: that provider's whole body is this same lookup followed by this same wrapping,
        // so routing through it would run the identity query twice per re-login and give the firewall a
        // second, unlocked read of a row this method has already decided about.
        $this->security->login(
            new SecurityUser($user, $password),
            firewallName: self::FIREWALL,
            attributes: [
                SecondStepLoginGate::PROOF_ATTRIBUTE => $secondStep,
                SessionMintingSuccessListener::ORGANIZATION_ATTRIBUTE => $organizationId,
            ],
        );
    }
}

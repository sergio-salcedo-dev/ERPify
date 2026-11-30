<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Security;

use Erpify\Iam\Identity\Application\ProveSecondStepAtSignIn;
use Erpify\Iam\Identity\Application\SecondStep;
use LogicException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Authenticator\Debug\TraceableAuthenticator;
use Symfony\Component\Security\Http\Authenticator\JsonLoginAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Throwable;

/**
 * The one gate every login of the `main` firewall passes before anything is minted: an identity with an enabled
 * second factor is admitted only behind its code, whatever path signed it in (owner's decisions of 2026-11-22 and
 * 2026-11-29).
 *
 * **It decides by how the login was authenticated, never by what the body says.** A login carrying a
 * {@see SecondStep} statement — the passport attribute {@see ReauthenticateDevice} sets, after its caller proved the
 * second step — passes when the statement names the identity signing in. A login the JSON authenticator verified a
 * password for evaluates the code that came in the same request body ({@see ProveSecondStepAtSignIn}): none answers
 * `second-factor-required`, a refused one the sign-in's uniform 401, whose count commits. Anything else is refused:
 * a programmatic login with no statement is a caller that forgot to ask. The authenticator alone cannot tell the two
 * kinds apart — `Security::login()` borrows the firewall's only authenticator, the JSON one — so the passport's
 * password credentials are what mark the interactive sign-in.
 *
 * **Above the framework's own listeners**, which all sit at priority 0 — the login throttle's reset, the session id
 * migration and the password rehash — and above the application's lockout clear, session rotation and session mint.
 * A sign-in withheld here therefore resets no throttle, rehashes nothing, clears no lockout and writes no session
 * row; the code step pays no key derivation either, so every outcome of a sign-in costs exactly the one password
 * verification the firewall already made.
 *
 * **A withheld login is undone before the refusal leaves.** The authenticator put the token in storage before this
 * event, and `ContextListener` would serialise it into the session on the way out, so the token is cleared first and
 * the native session invalidated second; the cookie the response then carries authenticates nothing. The refusals
 * are domain exceptions and never a Symfony authentication exception: thrown from this event, one of those would be
 * taken by the firewall's exception listener rather than the RFC 9457 pipeline that gives the uniform body.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the event, passport, authenticator and request it reads, answered
 *                                                   through one prover
 */
#[AsEventListener(event: LoginSuccessEvent::class, priority: self::PRIORITY)]
final readonly class SecondStepLoginGate
{
    public const int PRIORITY = 64;

    /** The passport attribute carrying what the second step concluded for a programmatic login. */
    public const string PROOF_ATTRIBUTE = 'erpify_second_step';

    private const string CODE_FIELD = 'code';

    /** What a code that is not a string is evaluated as: six characters, none of them a digit. */
    private const string NOT_A_CODE = 'xxxxxx';

    public function __construct(
        private ProveSecondStepAtSignIn $proveSecondStep,
        private TokenStorageInterface $tokenStorage,
    ) {
    }

    public function __invoke(LoginSuccessEvent $event): void
    {
        try {
            $this->decide($event);
        } catch (Throwable $throwable) {
            $this->tokenStorage->setToken(null);
            $event->getRequest()->getSession()->invalidate();

            throw $throwable;
        }
    }

    private function decide(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        $userId = $user instanceof SecurityUser ? $user->id() : null;

        if (null === $userId) {
            throw new LogicException('A login reached the second-step gate without an identity it can name.');
        }

        $statement = $event->getPassport()->getAttribute(self::PROOF_ATTRIBUTE);

        if ($statement instanceof SecondStep) {
            if (!$statement->concerns($userId)) {
                throw new LogicException('A login carried a second-step statement about another identity.');
            }

            return;
        }

        if (!$this->isPasswordSignIn($event)) {
            throw new LogicException('A login with neither a second-step statement nor a verified password.');
        }

        // Recorded on the passport so the minting re-checks it against the factor as it stands at mint time: a factor
        // enabled concurrently after "not required" was decided must not be handed a session.
        $event->getPassport()->setAttribute(
            self::PROOF_ATTRIBUTE,
            $this->proveSecondStep->prove($userId, $this->presentedCode($event->getRequest())),
        );
    }

    private function isPasswordSignIn(LoginSuccessEvent $event): bool
    {
        $authenticator = $event->getAuthenticator();

        if ($authenticator instanceof TraceableAuthenticator) {
            $authenticator = $authenticator->getAuthenticator();
        }

        return $authenticator instanceof JsonLoginAuthenticator
            && $event->getPassport()->hasBadge(PasswordCredentials::class);
    }

    /**
     * The `code` member of the JSON body: `null` when it is absent, and {@see self::NOT_A_CODE} — a fixed value the
     * algorithm can never match — when it is present but not a string, so a malformed code is counted like a wrong
     * one and nothing a client sends shapes the string that is evaluated. A string longer than any code reaches the
     * verifier as sent, which refuses it without spending or counting anything.
     */
    private function presentedCode(Request $request): ?string
    {
        try {
            $code = $request->toArray()[self::CODE_FIELD] ?? null;
        } catch (JsonException) {
            return null;
        }

        if (null === $code || \is_string($code)) {
            return $code;
        }

        return self::NOT_A_CODE;
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Infrastructure\Http;

use Erpify\Iam\Identity\Application\ProveActorPassword;
use Erpify\Iam\Identity\Application\Resource\SessionNotOpenedResource;
use Erpify\Iam\Identity\Application\SecondStep;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Infrastructure\Security\PasswordHasher;
use Erpify\Iam\Identity\Infrastructure\Security\ReauthenticateDeviceBestEffort;
use Erpify\Iam\Identity\Infrastructure\Security\ReauthenticationOutcome;
use Erpify\Iam\Invitation\Application\AcceptanceProof;
use Erpify\Iam\Invitation\Application\AcceptInvitation;
use Erpify\Iam\Invitation\Infrastructure\Security\InvitationAcceptThrottle;
use Erpify\Iam\Invitation\Infrastructure\Security\InvitationAccountProofThrottle;
use Erpify\Shared\Http\Infrastructure\Responder\ResourceResponder;
use Erpify\Shared\Http\Infrastructure\StrictRequestPayload;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

/**
 * `POST /api/v1/backoffice/invitations/accept` — the one public write of the invitation flow. It is a
 * `PUBLIC_ACCESS` route INSIDE the `main` firewall (like `/login`), so
 * {@see ReauthenticateDeviceBestEffort} resolves the
 * firewall and the established login path — the anti-fixation session `migrate(true)` and
 * {@see \Erpify\Iam\Identity\Infrastructure\Security\SessionMintingSuccessListener} — is reused rather than
 * duplicated.
 *
 * Ordering is load-bearing: the person and their membership commit INSIDE {@see AcceptInvitation}'s transaction
 * FIRST; only then does the login run, on the committed ACTIVE identity, so a session is never minted for a
 * half-accepted invitation. It opens the organization that invited, whichever the browser was working in. Password
 * hashing and verifying are Infrastructure concerns done here — but handed over as work the use case only does once
 * the token has resolved live, so a dead link never costs a KDF run (an unauthenticated argon2id per garbage POST
 * would be a CPU-amplification vector).
 *
 * **An address with an account proves that account.** The mailbox alone would let whoever reads it join an organization
 * in somebody's name, so the password and the code are checked as on every route that re-proves them. The guesses are
 * bounded by a budget of this route alone ({@see InvitationAccountProofThrottle}): the one the signed-in routes share
 * is the owner's, and whoever holds a link would spend it for them.
 *
 * CSRF is defence in depth, not the primary control: same-origin is enforced by
 * {@see AcceptInvitationOriginListener} (403), and the token itself is single-use and opaque. The native
 * stateless CSRF token (`#[IsCsrfTokenValid]`, session-free) is the second layer. What it proves is narrow:
 * the manager length-checks the value, then reads same-origin off `Sec-Fetch-Site` when the browser sent that
 * header and falls back to comparing `Origin`/`Referer` only when it did not; the alternative path is a
 * double-submit cookie, which this client never sets. So the token must be PRESENT, but its value is never
 * verified against anything.
 *
 * The header carries it because the body is the application contract — {@see StrictRequestPayload} refuses
 * any member the payload does not declare, and a transport credential is not something
 * {@see AcceptInvitationRequest} should have to model. It also fails fast: a missing `X-CSRF-Token` is
 * refused before origin is consulted. What it does NOT add is a barrier independent of origin — a
 * cross-origin caller is already refused by the origin check above, and anyone able to forge `Origin` can
 * set a custom header just as easily. The token alone never admits a request.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") two proofs of who accepts, and the sign-in that follows
 */
#[Route('/invitations/accept', name: self::ROUTE_NAME, methods: ['POST'])]
#[IsCsrfTokenValid(self::CSRF_TOKEN_ID, tokenKey: 'X-CSRF-Token', tokenSource: IsCsrfTokenValid::SOURCE_HEADER)]
final readonly class AcceptInvitationController
{
    public const string ROUTE_NAME = 'iam_invitation_accept';

    public const string CSRF_TOKEN_ID = 'invitation_accept';

    public function __construct(
        private AcceptInvitation $acceptInvitation,
        private PasswordHasher $passwordHasher,
        private ProveActorPassword $proveActorPassword,
        private InvitationAccountProofThrottle $accountProofThrottle,
        private ReauthenticateDeviceBestEffort $reauthenticateDevice,
        private InvitationAcceptThrottle $throttle,
        private ResourceResponder $resourceResponder,
    ) {
    }

    public function __invoke(#[StrictRequestPayload] AcceptInvitationRequest $request, Request $httpRequest): Response
    {
        $budget = $this->throttle->spend(\explode('.', $request->token, 2)[0]);

        // Only to whoever holds the whole link: to anybody else a 429 would confirm that the selector exists, and to
        // them a refusal as a dead link would be false. So the secret is compared past the budget too, which caps the
        // hashing and the proof that follow and not the guesses at a secret of 256 random bits.
        if (!$budget->accepted) {
            $this->acceptInvitation->ensureOpens($request->token);
            $budget->stampOn($httpRequest);

            throw $budget->refusal();
        }

        $accepted = $this->acceptInvitation->accept($request->token, $this->proofFrom($request));

        // Post-commit: authenticate the ACTIVE identity through the real firewall so LoginSuccessEvent
        // fires once — reusing the native id regeneration and the session-minting listener, and re-reading
        // the aggregate so the admission wall is weighed in full rather than the half a programmatic login runs.
        $outcome = $this->reauthenticateDevice->reauthenticate(
            $accepted->email,
            $accepted->secondStep,
            $accepted->organizationId,
        );

        if (ReauthenticationOutcome::AccessSuspended === $outcome) {
            return $this->resourceResponder->respond(
                new SessionNotOpenedResource(SessionNotOpenedResource::ACCESS_SUSPENDED),
            );
        }

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    private function proofFrom(AcceptInvitationRequest $request): AcceptanceProof
    {
        $currentPassword = $request->currentPassword;

        if (null === $currentPassword) {
            return AcceptanceProof::withNewPassword(
                fn (): HashedPassword => HashedPassword::fromHash(
                    $this->passwordHasher->hash((string) $request->password),
                ),
            );
        }

        return AcceptanceProof::ofAccount(function (string $accountId) use ($currentPassword, $request): SecondStep {
            $this->accountProofThrottle->ensureWithinBudget($accountId);

            return $this->proveActorPassword->ensure(
                $accountId,
                fn (HashedPassword $stored): bool => $this->passwordHasher->verify(
                    $currentPassword,
                    $stored->toString(),
                ),
                $request->code,
            );
        });
    }
}

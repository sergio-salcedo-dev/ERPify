<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Controller;

use DateTimeImmutable;
use DateTimeInterface;
use Erpify\Iam\Identity\Application\ConfirmTotpFactor;
use Erpify\Iam\Identity\Application\Resource\SessionNotOpenedResource;
use Erpify\Iam\Identity\Application\Resource\TotpFactorEnabledResource;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Infrastructure\Http\ConfirmTotpFactorRequest;
use Erpify\Iam\Identity\Infrastructure\Security\ReauthenticateDeviceBestEffort;
use Erpify\Iam\Identity\Infrastructure\Security\ReauthenticationOutcome;
use Erpify\Iam\Identity\Infrastructure\Security\SecondFactorConfirmThrottle;
use Erpify\Iam\Identity\Infrastructure\Security\SecurityUser;
use Erpify\Shared\Http\Infrastructure\Responder\ResourceResponder;
use Erpify\Shared\Http\Infrastructure\StrictRequestPayload;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * `POST /me/second-factor/totp/confirm` — the signed-in identity enables its pending TOTP factor with a code
 * computed from the secret its enrolment showed, resolving to `/api/v1/me/second-factor/totp/confirm`.
 *
 * It is a `code-proof` route of `api/.credential-proof-policy` (owner's decision of 2026-11-28, ADR
 * `two-step-verification.md` D3): it spends {@see SecondFactorConfirmThrottle}, a bucket of its own (never the second
 * step's), before the use case verifies the code. That budget is an attenuator: `lock_factory: null` lets a burst
 * overrun it and the filesystem pool resets on deploy. The wall on guessing the code is the enrolment itself — a
 * pending factor closes after ten minutes or five wrong codes, counted on its row and committed although each refused
 * request fails, and only a new enrolment behind the password restarts it. No password is asked: the secret it
 * confirms was created behind a password re-proof and shown only in that response, so the recovery codes this
 * answers with go to whoever computes a code from it; a session that reaches this route without having enrolled can
 * at best enable the OWNER's pending authenticator, and cannot compute the code that would hand it the codes.
 *
 * Once the factor is enabled the use case has revoked every session of the identity; this action then signs the
 * device that asked back in ({@see ReauthenticateDeviceBestEffort}), as `POST /me/password` does, so it is the one
 * device left signed in.
 *
 * Answers **200** with the instant the factor took effect and the ten recovery codes the activation issued, marked
 * `Cache-Control: no-store` because it is the one response that shows them. Somebody suspended while they confirmed
 * gets the same answer with the `reason` nobody was signed back in. The secret never appears in it.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the HTTP edge of one act and its two outcomes
 */
#[Route('/me/second-factor/totp/confirm', name: self::ROUTE_NAME, methods: ['POST'])]
final readonly class ConfirmTotpFactorController
{
    public const string ROUTE_NAME = 'iam_me_confirm_totp';

    public function __construct(
        private ConfirmTotpFactor $confirmTotpFactor,
        private SecondFactorConfirmThrottle $secondFactorConfirmThrottle,
        private ReauthenticateDeviceBestEffort $reauthenticateDevice,
        private ResourceResponder $resourceResponder,
    ) {
    }

    public function __invoke(
        #[CurrentUser]
        SecurityUser $user,
        #[StrictRequestPayload]
        ConfirmTotpFactorRequest $request,
    ): Response {
        $identityId = $user->id() ?? throw new LogicException('An authenticated identity must have an id.');

        $this->secondFactorConfirmThrottle->ensureWithinBudget($identityId);

        $confirmed = $this->confirmTotpFactor->enableWithCode(
            $identityId,
            HashedPassword::fromHash((string) $user->getPassword()),
            $request->code,
        );
        $enabledAt = $confirmed->factor->enabledAt()
            ?? throw new LogicException('A confirmed factor must carry its instant.');

        $outcome = $this->reauthenticateDevice->reauthenticate($user->getUserIdentifier(), $confirmed->secondStep);

        $reason = ReauthenticationOutcome::AccessSuspended === $outcome
            ? SessionNotOpenedResource::ACCESS_SUSPENDED
            : null;

        $response = $this->resourceResponder->respond(
            new TotpFactorEnabledResource($this->atom($enabledAt), $confirmed->recoveryCodes, $reason),
            Response::HTTP_OK,
        );
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    private function atom(DateTimeImmutable $instant): string
    {
        return $instant->format(DateTimeInterface::ATOM);
    }
}

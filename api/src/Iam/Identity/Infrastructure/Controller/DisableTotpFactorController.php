<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Controller;

use Erpify\Iam\Identity\Application\DisableTotpFactor;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Infrastructure\Http\DisableTotpFactorRequest;
use Erpify\Iam\Identity\Infrastructure\Security\CurrentPasswordProofThrottle;
use Erpify\Iam\Identity\Infrastructure\Security\PasswordHasher;
use Erpify\Iam\Identity\Infrastructure\Security\SecondFactorDisableThrottle;
use Erpify\Iam\Identity\Infrastructure\Security\SecurityUser;
use Erpify\Shared\Http\Infrastructure\StrictRequestPayload;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * `POST /me/second-factor/totp/disable` — the signed-in identity turns its own second factor off, resolving to
 * `/api/v1/me/second-factor/totp/disable`. No `#[IsGranted]` and no role gate, for the reason the enrolment has none:
 * the subject is always the caller's own identity.
 *
 * It is the founding route of the `code-proof` class of `api/.credential-proof-policy` (owner's decision of
 * 2026-11-28): an act proven by the factor it removes. It spends the shared {@see CurrentPasswordProofThrottle}
 * bucket, because it also re-proves the password, and the route's own {@see SecondFactorDisableThrottle} bucket,
 * both before the use case; the use case then verifies the password and only after it the code (owner, Dc,
 * 2026-11-29), whose refusal is counted on the factor row by the same count the sign-in spends.
 *
 * No CSRF token, matching the other authenticated writes: the body carries the current password, which a cross-site
 * forgery does not know, and the endpoint is JSON-only ({@see StrictRequestPayload}).
 *
 * Answers **204**. The factor's row, its recovery codes and its key are gone; the identity signs in with its password
 * alone and may enrol again.
 */
#[Route('/me/second-factor/totp/disable', name: self::ROUTE_NAME, methods: ['POST'])]
final readonly class DisableTotpFactorController
{
    public const string ROUTE_NAME = 'iam_me_disable_totp';

    public function __construct(
        private DisableTotpFactor $disableTotpFactor,
        private PasswordHasher $passwordHasher,
        private CurrentPasswordProofThrottle $currentPasswordProofThrottle,
        private SecondFactorDisableThrottle $secondFactorDisableThrottle,
    ) {
    }

    public function __invoke(
        #[CurrentUser]
        SecurityUser $user,
        #[StrictRequestPayload]
        DisableTotpFactorRequest $request,
    ): Response {
        $identityId = $user->id() ?? throw new LogicException('An authenticated identity must have an id.');

        $this->currentPasswordProofThrottle->ensureWithinBudget($identityId);
        $this->secondFactorDisableThrottle->ensureWithinBudget($identityId);

        $this->disableTotpFactor->disable(
            $identityId,
            fn (HashedPassword $stored): bool => $this->passwordHasher->verify(
                $request->currentPassword,
                $stored->toString(),
            ),
            $request->code,
        );

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}

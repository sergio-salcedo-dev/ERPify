<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Controller;

use Erpify\Iam\Identity\Application\GenerateRecoveryCodes;
use Erpify\Iam\Identity\Application\Resource\RecoveryCodesResource;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Infrastructure\Http\GenerateRecoveryCodesRequest;
use Erpify\Iam\Identity\Infrastructure\Security\CurrentPasswordProofThrottle;
use Erpify\Iam\Identity\Infrastructure\Security\PasswordHasher;
use Erpify\Iam\Identity\Infrastructure\Security\SecurityUser;
use Erpify\Shared\Http\Infrastructure\Responder\ResourceResponder;
use Erpify\Shared\Http\Infrastructure\StrictRequestPayload;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * `POST /me/second-factor/recovery-codes` — the signed-in identity issues a fresh set of recovery codes for its
 * enabled second factor, resolving to `/api/v1/me/second-factor/recovery-codes`; every code of an earlier issue stops
 * working. It also serves a factor enabled before recovery codes existed (owner's decision of 2026-11-28).
 *
 * It creates credentials of the caller's own, so it is `credential-affecting` in `api/.credential-proof-policy`:
 * {@see CurrentPasswordProofThrottle} runs first and spends the SAME per-identity bucket as the other password
 * re-proofs, then the use case re-proves the password and, after it, the code of the enabled factor.
 *
 * Answers **201** with the ten codes — the ONE response that ever carries them — marked `Cache-Control: no-store`,
 * so no browser or intermediary cache keeps a copy of a credential.
 */
#[Route('/me/second-factor/recovery-codes', name: self::ROUTE_NAME, methods: ['POST'])]
final readonly class GenerateRecoveryCodesController
{
    public const string ROUTE_NAME = 'iam_me_generate_recovery_codes';

    public function __construct(
        private GenerateRecoveryCodes $generateRecoveryCodes,
        private PasswordHasher $passwordHasher,
        private CurrentPasswordProofThrottle $currentPasswordProofThrottle,
        private ResourceResponder $resourceResponder,
    ) {
    }

    public function __invoke(
        #[CurrentUser]
        SecurityUser $user,
        #[StrictRequestPayload]
        GenerateRecoveryCodesRequest $request,
    ): Response {
        $identityId = $user->id() ?? throw new LogicException('An authenticated identity must have an id.');

        $this->currentPasswordProofThrottle->ensureWithinBudget($identityId);

        $codes = $this->generateRecoveryCodes->generate(
            $identityId,
            fn (HashedPassword $stored): bool => $this->passwordHasher->verify(
                $request->currentPassword,
                $stored->toString(),
            ),
            $request->code,
        );

        $response = $this->resourceResponder->respond(new RecoveryCodesResource($codes), Response::HTTP_CREATED);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}

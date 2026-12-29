<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Controller;

use Erpify\Iam\Identity\Application\LockedFactorConfirmation;
use Erpify\Iam\Identity\Application\OrganizationPeople;
use Erpify\Iam\Identity\Application\ProveActorPassword;
use Erpify\Iam\Identity\Application\ResetSecondFactor;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Infrastructure\Http\ResetSecondFactorRequest;
use Erpify\Iam\Identity\Infrastructure\Security\CurrentPasswordProofThrottle;
use Erpify\Iam\Identity\Infrastructure\Security\PasswordHasher;
use Erpify\Iam\Identity\Infrastructure\Security\SecurityUser;
use Erpify\Shared\Http\Infrastructure\StrictRequestPayload;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Administrative second-factor reset, gated by `users.resetSecondFactor` — a resource is governed, not a route, the
 * same string-literal pattern as the unlock and erase controllers. Mounts under `/api/v1`, resolving to
 * `POST /api/v1/backoffice/users/{id}/second-factor/reset`; a POST because the caller's proof travels in a body, and a
 * reset leaves nothing to serialize, so success is `204 No Content`.
 *
 * **Every reset re-proves the CALLER's current password**, and the caller's own code when the caller holds a factor
 * ({@see ProveActorPassword}): it removes a protection another person chose, so a stolen administrator session must
 * not be enough to strip it. The proof spends the one per-identity budget the credential routes share
 * ({@see CurrentPasswordProofThrottle}), after the permission check so a refused caller spends nothing, and it runs
 * BEFORE the id is validated or looked up, so a malformed id, a self-target, an absent identity and an identity with
 * no factor all answer only to a caller who has proved the password. It lives here and not in
 * {@see ResetSecondFactor} because the operator console drives that use case with no session behind it
 * (`identity:second-factor:reset`).
 *
 * The self-target refusal (409), the `Uuid::ensure` edge (400), the absent identity (404), the absent factor (409), the
 * unconfirmed reset of a locked factor (409), the transaction, the session revocation and the notices all live in
 * {@see ResetSecondFactor}. The proof's three
 * collaborators are named in this body because `make php.lint.credential-proof` reads the calls as tokens inside the
 * bound action, so folding them behind one facade would blind the gate.
 */
#[Route('/backoffice/users/{id}/second-factor/reset', name: self::ROUTE_NAME, methods: ['POST'])]
#[IsGranted('users.resetSecondFactor')]
final readonly class UserResetSecondFactorController
{
    public const string ROUTE_NAME = 'backoffice_user_reset_second_factor';

    public function __construct(
        private ResetSecondFactor $resetSecondFactor,
        private OrganizationPeople $people,
        private ProveActorPassword $proveActorPassword,
        private PasswordHasher $passwordHasher,
        private CurrentPasswordProofThrottle $currentPasswordProofThrottle,
    ) {
    }

    public function __invoke(
        #[CurrentUser]
        SecurityUser $actor,
        string $id,
        #[StrictRequestPayload]
        ResetSecondFactorRequest $request,
    ): Response {
        $actorId = $actor->id() ?? throw new LogicException('An authenticated identity must have an id.');

        $this->currentPasswordProofThrottle->ensureWithinBudget($actorId);

        $this->proveActorPassword->ensure(
            $actorId,
            fn (HashedPassword $stored): bool => $this->passwordHasher->verify(
                $request->currentPassword,
                $stored->toString(),
            ),
            $request->code,
        );

        $this->people->ensureIncludes($id);

        $this->resetSecondFactor->run(
            $id,
            $request->confirmLockedFactor ? LockedFactorConfirmation::Given : LockedFactorConfirmation::Withheld,
        );

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}

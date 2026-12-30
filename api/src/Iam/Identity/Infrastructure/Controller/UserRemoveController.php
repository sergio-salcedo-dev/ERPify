<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Controller;

use Erpify\Iam\Identity\Application\IrreversibleActLimits;
use Erpify\Iam\Identity\Application\ProveActorPassword;
use Erpify\Iam\Identity\Application\RemoveFromOrganization;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Infrastructure\Http\RemoveFromOrganizationRequest;
use Erpify\Iam\Identity\Infrastructure\Security\CurrentPasswordProofThrottle;
use Erpify\Iam\Identity\Infrastructure\Security\PasswordHasher;
use Erpify\Iam\Identity\Infrastructure\Security\SecurityUser;
use Erpify\Shared\Http\Infrastructure\StrictRequestPayload;
use Erpify\Shared\Http\Infrastructure\Upload\RequestTimeLimit;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * An administrator removes a person from their organization: `POST /api/v1/backoffice/users/{id}/remove`, under the
 * permission of the erasure, because it ends in one when the person belongs to no other organization.
 *
 * The answer is a `204` with no body in both cases. Which one it was would say whether the person works elsewhere, and
 * {@see RemoveFromOrganization} answers neither way.
 *
 * It re-proves the caller's password before the id is looked at, spending the budget the credential routes share, for
 * the reasons {@see UserEraseController} gives.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[Route('/backoffice/users/{id}/remove', name: self::ROUTE_NAME, methods: ['POST'])]
#[IsGranted('users.erase')]
final readonly class UserRemoveController
{
    public const string ROUTE_NAME = 'backoffice_user_remove';

    public function __construct(
        private RemoveFromOrganization $removeFromOrganization,
        private ProveActorPassword $proveActorPassword,
        private PasswordHasher $passwordHasher,
        private CurrentPasswordProofThrottle $currentPasswordProofThrottle,
        private RequestTimeLimit $timeLimit,
    ) {
    }

    public function __invoke(
        #[CurrentUser]
        SecurityUser $actor,
        string $id,
        #[StrictRequestPayload]
        RemoveFromOrganizationRequest $request,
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

        $this->timeLimit->arm(IrreversibleActLimits::REQUEST_SECONDS);
        $this->removeFromOrganization->run($id);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Controller;

use Erpify\Iam\Identity\Application\UserAvatarRemover;
use Erpify\Iam\Identity\Application\UserFinder;
use Erpify\Iam\Identity\Domain\Exception\AvatarOwnerOnly;
use Erpify\Shared\Audit\Application\ActorContextFactory;
use Erpify\Shared\Http\Infrastructure\Responder\ResponderInterface;
use Erpify\Shared\Images\Infrastructure\Http\ImageRequestThrottle;
use Erpify\Shared\Kernel\Application\Result;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Removes the caller's own avatar. Idempotent: `204` whether or not one is held, and nothing is queued or audited when
 * none is. Owner only, for the reason {@see UserAvatarPutController} gives, and a refusal is budgeted and recorded
 * the way it describes.
 */
#[Route('/backoffice/users/{id}/avatar', name: 'backoffice_user_avatar_remove', methods: ['DELETE'])]
final readonly class UserAvatarDeleteController
{
    public function __construct(
        private ActorContextFactory $actorContext,
        private UserFinder $userFinder,
        private ImageRequestThrottle $imageRequestThrottle,
        private UserAvatarRemover $userAvatarRemover,
        private ResponderInterface $responder,
    ) {
    }

    public function __invoke(string $id): Response
    {
        if (!$this->actorContext->current()->isUser($id)) {
            $this->imageRequestThrottle->ensureWithinWriteBudget();

            throw new AvatarOwnerOnly();
        }

        $user = $this->userFinder->find($id);
        $this->imageRequestThrottle->ensureWithinWriteBudget();

        $this->userAvatarRemover->remove((string) $user->getId());

        return $this->responder->respond(Result::noContent());
    }
}

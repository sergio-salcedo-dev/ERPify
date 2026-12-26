<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Controller;

use Erpify\Iam\Identity\Application\UserAvatarSetter;
use Erpify\Iam\Identity\Application\UserFinder;
use Erpify\Iam\Identity\Domain\Exception\AvatarOwnerOnly;
use Erpify\Shared\Audit\Application\ActorContextFactory;
use Erpify\Shared\Http\Infrastructure\Responder\BareResourceResponder;
use Erpify\Shared\Http\Infrastructure\Upload\RawBodyRoute;
use Erpify\Shared\Images\Application\Resource\HeldImageResource;
use Erpify\Shared\Images\Infrastructure\Http\ImageRequestBodyReader;
use Erpify\Shared\Images\Infrastructure\Http\ImageRequestThrottle;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Sets or replaces the caller's own avatar from the raw bytes of the body. Mounts under `/api/v1`, resolving to
 * `PUT /api/v1/backoffice/users/{id}/avatar`.
 *
 * **There is no permission, and no one but the owner.** The firewall authenticates; the rule is that the caller's id
 * is `{id}`, an administrator's included, so nobody sets or clears another person's face. That check is the first
 * thing the action does and runs on the unvalidated string (the comparison is case-insensitive and a malformed id
 * can never equal a session's), so a refusal costs no lookup and no read and does not tell a stranger whether the
 * target exists.
 *
 * The order is the contract: the owner check, the id's syntax and the user's existence, the identity's write budget,
 * and only then the body — so a refusal on any earlier step stores nothing and costs no read.
 *
 * **A refusal spends the caller's write budget on this route before it is raised.** Raising it writes one `security`
 * row ({@see \Erpify\Iam\Identity\Infrastructure\Http\AvatarWriteRefusalAuditListener}), so the budget is what
 * bounds the rows an identity can write by aiming at other people: a caller over it is answered 429 and writes none.
 * It is the bucket the caller's own writes spend, keyed on the caller and the route and never on the target, so it
 * answers the same whoever is aimed at, and a caller writing their own avatar never spends it twice.
 */
#[Route(
    '/backoffice/users/{id}/avatar',
    name: 'backoffice_user_avatar_set',
    defaults: [RawBodyRoute::ATTRIBUTE => true],
    methods: ['PUT'],
)]
final readonly class UserAvatarPutController
{
    public function __construct(
        private ActorContextFactory $actorContext,
        private UserFinder $userFinder,
        private ImageRequestThrottle $imageRequestThrottle,
        private ImageRequestBodyReader $imageRequestBodyReader,
        private UserAvatarSetter $userAvatarSetter,
        private BareResourceResponder $bareResourceResponder,
    ) {
    }

    public function __invoke(string $id, Request $request): JsonResponse
    {
        if (!$this->actorContext->current()->isUser($id)) {
            $this->imageRequestThrottle->ensureWithinWriteBudget();

            throw new AvatarOwnerOnly();
        }

        $user = $this->userFinder->find($id);
        $this->imageRequestThrottle->ensureWithinWriteBudget();
        $body = $this->imageRequestBodyReader->read($request);

        $imageId = $this->userAvatarSetter->set((string) $user->getId(), $body->bytes, $body->declaredMediaType);

        // The id reaches the caller who just wrote it and nobody else; no read model carries it.
        return $this->bareResourceResponder->respond(new HeldImageResource($imageId->toString()));
    }
}

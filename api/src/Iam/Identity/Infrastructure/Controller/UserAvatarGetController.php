<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Controller;

use Erpify\Iam\Identity\Application\OrganizationPeople;
use Erpify\Iam\Identity\Application\UserFinder;
use Erpify\Iam\Identity\Domain\Exception\UserAvatarNotHeld;
use Erpify\Iam\Identity\Infrastructure\Security\UserAvatarVoter;
use Erpify\Shared\Images\Application\CanonicalImageFinder;
use Erpify\Shared\Images\Domain\ImageId;
use Erpify\Shared\Images\Infrastructure\Http\ImageBodyIsolationHeaders;
use Erpify\Shared\Images\Infrastructure\Http\ImageRequestThrottle;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * `GET /api/v1/backoffice/users/{id}/avatar` — the bytes of the avatar the target user holds NOW, and the only way to
 * read one: an avatar belongs to a person and to no organization, so the shared `GET /images/{imageId}` answers its id
 * as one that never existed, and the user Resource DTOs expose `hasAvatar` and never the id.
 * The image is resolved only through the target's current `avatarImageId`; nothing here takes an image id from the
 * request.
 *
 * **Who may read:** the user themself or a caller holding `users.read`, decided by {@see UserAvatarVoter} before the
 * action runs, so a refused caller learns nothing about whether the user exists. **Cache:** `no-store`, because the
 * image of an erased person must stop being retrievable when the queue drains and no finite window satisfies a zero
 * deletion promise (`docs/adr/image-read-route-contract.md` `D1:avatar`). **No audit row:** the route name ends in
 * `_avatar_get`, which `AuditPolicy` excludes by name, so a list page of N avatars writes no N rows; the writes are
 * the only trace.
 *
 * What follows the grant is the order the shared route keeps: the read budget is spent before anything is looked up,
 * then the user, then the id they hold (none is a 404 of its own), then the verified read.
 */
#[Route('/backoffice/users/{id}/avatar', name: self::ROUTE_NAME, methods: ['GET'])]
#[IsGranted(UserAvatarVoter::READ, subject: 'id')]
final readonly class UserAvatarGetController
{
    public const string ROUTE_NAME = 'backoffice_user_avatar_get';

    public function __construct(
        private UserFinder $userFinder,
        private OrganizationPeople $people,
        private ImageRequestThrottle $imageRequestThrottle,
        private CanonicalImageFinder $canonicalImageFinder,
    ) {
    }

    public function __invoke(string $id): Response
    {
        $this->imageRequestThrottle->ensureWithinReadBudget();

        $this->people->ensureIncludes($id);

        $user = $this->userFinder->find($id);
        $avatarImageId = $user->getAvatarImageId();

        if (null === $avatarImageId) {
            throw UserAvatarNotHeld::forUser($id);
        }

        $image = $this->canonicalImageFinder->findOfNobody(ImageId::fromString($avatarImageId));

        $response = new Response($image->bytes);

        // The canonical media type off the row, never sniffed from the bytes and never echoed from the request.
        $response->headers->set('Content-Type', $image->mediaType);
        $response->headers->set('Content-Length', (string) \strlen($image->bytes));
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Cache-Control', 'no-store');

        ImageBodyIsolationHeaders::applyTo($response);

        return $response;
    }
}

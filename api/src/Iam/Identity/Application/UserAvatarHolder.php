<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Audit\Domain\AuditResource;
use Erpify\Shared\Images\Application\ImageHolder;
use Erpify\Shared\Images\Domain\ImageId;
use Override;

/**
 * A user as the owner of one avatar, for {@see \Erpify\Shared\Images\Application\ImageAttachment}. The user row is
 * the lock of the whole protocol: it is taken first and held to the end of the attach unit, so two writers on one
 * user take it in turn and each replaced id is released once, and the identity erasure — which takes the same row —
 * decides every race with a write. Stateless, so one instance serves every request of a long-lived worker.
 *
 * **Every write leaves one `UserAvatar` audit row, written here because `attach()` runs inside the unit that
 * commits the change.** `User` is not an `AuditedEntity` (its credential would enter the diff), so nothing else
 * records the write. The row is `security`, which is inserted synchronously on the writing connection: it commits
 * with the mutation and the queued release or rolls back with them, and a failure to write it fails the write. The
 * operation is the action's name — set, replaced or removed — and the row carries no metadata at all: the image id
 * names no person, but a row that names it would pin a face to a moment in a store no erasure of the image reaches.
 */
final readonly class UserAvatarHolder implements ImageHolder
{
    public const string SET_ACTION = 'USER_AVATAR_SET';

    public const string REPLACED_ACTION = 'USER_AVATAR_REPLACED';

    public const string REMOVED_ACTION = 'USER_AVATAR_REMOVED';

    public function __construct(
        private UserRepository $userRepository,
        private UserFinder $userFinder,
        private AuditLogger $auditLogger,
    ) {
    }

    /** Nobody's: a person has one face in every organization they work in, and none of those owns it. */
    #[Override]
    public function organizationOfItsImages(): ?string
    {
        return null;
    }

    #[Override]
    public function lockAndRead(string $ownerId): ?ImageId
    {
        $avatarImageId = $this->userFinder->findForUpdate($ownerId)->getAvatarImageId();

        return null === $avatarImageId ? null : ImageId::fromString($avatarImageId);
    }

    /**
     * Reads the user {@see lockAndRead()} just loaded and locked, from the identity map it was refreshed into, so
     * the id replaced is the id the lock froze.
     */
    #[Override]
    public function attach(string $ownerId, ?ImageId $imageId): void
    {
        $user = $this->userFinder->find($ownerId);
        $held = $user->getAvatarImageId();

        $user->changeAvatar($imageId?->toString());

        $this->userRepository->save($user);

        $this->auditLogger->log(
            $this->actionFor($held, $imageId),
            AuditLevel::SECURITY,
            AuditResource::of(FulfilIdentityErasure::AVATAR_RESOURCE_TYPE, $ownerId),
        );
    }

    private function actionFor(?string $held, ?ImageId $new): string
    {
        return match (true) {
            !$new instanceof ImageId => self::REMOVED_ACTION,
            null === $held => self::SET_ACTION,
            default => self::REPLACED_ACTION,
        };
    }
}

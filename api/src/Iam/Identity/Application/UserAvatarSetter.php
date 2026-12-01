<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Exception\UserNotFound;
use Erpify\Shared\Images\Application\ImageAttachment;
use Erpify\Shared\Images\Domain\Exception\ImageProcessingException;
use Erpify\Shared\Images\Domain\ImageId;
use SensitiveParameter;

/**
 * Sets or replaces a user's avatar. The caller has already authenticated, proved the target is themself and found
 * the user, so the body is read only for a user that exists; what remains is the protocol of {@see ImageAttachment},
 * which stores the bytes, attaches the new id under the user's row lock and queues the release of the one it
 * replaces.
 */
final readonly class UserAvatarSetter
{
    public function __construct(
        private ImageAttachment $imageAttachment,
        private UserAvatarHolder $userAvatarHolder,
    ) {
    }

    /**
     * @throws UserNotFound             when the user is gone by the time the lock is taken (the new image is then
     *                                  released)
     * @throws ImageProcessingException when the bytes are not an acceptable image
     */
    public function set(string $userId, #[SensitiveParameter] string $bytes, ?string $declaredMediaType): ImageId
    {
        return $this->imageAttachment->replace($this->userAvatarHolder, $userId, $bytes, $declaredMediaType);
    }
}

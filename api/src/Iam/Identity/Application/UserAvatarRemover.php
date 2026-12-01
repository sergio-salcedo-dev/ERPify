<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Exception\UserNotFound;
use Erpify\Shared\Images\Application\ImageAttachment;

/**
 * Removes a user's avatar and queues its release. Idempotent: a user that holds none is left as it is, and neither a
 * release nor an audit row is written.
 */
final readonly class UserAvatarRemover
{
    public function __construct(
        private ImageAttachment $imageAttachment,
        private UserAvatarHolder $userAvatarHolder,
    ) {
    }

    /**
     * @throws UserNotFound
     */
    public function remove(string $userId): void
    {
        $this->imageAttachment->remove($this->userAvatarHolder, $userId);
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Erpify\Shared\ErrorContract\Domain\Exception\NotFound;

/**
 * The identity exists and holds no avatar, so there is nothing for the owner-scoped read to serve. A 404 through the
 * {@see NotFound} marker with its own `type`, distinct from `user-not-found`: the caller is already allowed to know
 * the user exists, and the placeholder the PWA shows is the same for both.
 */
final class UserAvatarNotHeld extends DomainException implements NotFound
{
    public static function forUser(string $userId): self
    {
        return new self(
            type: 'user-avatar-not-found',
            title: 'The user holds no avatar.',
            context: ['userId' => $userId],
        );
    }
}

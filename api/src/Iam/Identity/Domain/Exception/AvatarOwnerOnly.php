<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Erpify\Shared\ErrorContract\Domain\Exception\Forbidden;

/**
 * An avatar write aimed at someone else's identity. Only the user themself sets, replaces or removes their avatar,
 * an administrator included, so a caller whose id differs from the target's is refused before anything is looked up
 * and before the body is read. A specific 403 `avatar-owner-only` through the {@see Forbidden} marker; the title says
 * what the rule is and quotes no id.
 */
final class AvatarOwnerOnly extends DomainException implements Forbidden
{
    public function __construct()
    {
        parent::__construct(
            type: 'avatar-owner-only',
            title: 'Only the owner of an avatar may change it.',
        );
    }
}

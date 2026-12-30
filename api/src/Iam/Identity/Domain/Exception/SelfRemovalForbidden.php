<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\Conflict;
use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;

/**
 * Raised when an administrator removes themselves from their organization. The removal takes their id out of the trail,
 * the row that says who removed them included, so another administrator does it.
 */
final class SelfRemovalForbidden extends DomainException implements Conflict, SelfTargetedActForbidden
{
    public static function forActor(string $userId): self
    {
        return new self(
            type: 'self-removal-forbidden',
            title: 'An administrator cannot remove themselves from the organization.',
            context: ['userId' => $userId],
        );
    }
}

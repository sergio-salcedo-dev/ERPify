<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\Conflict;
use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;

/**
 * Raised when the person to be removed administers the organization that removes them, suspended or not. The demotion
 * comes first, for the reason {@see AdministratorErasureRequiresDemotion} gives; the last administrator cannot be
 * demoted, so an organization is never left with none. It says nothing of a role held in another organization.
 */
final class AdministratorRemovalRequiresDemotion extends DomainException implements Conflict
{
    public static function forUser(string $userId): self
    {
        return new self(
            type: 'administrator-removal-requires-demotion',
            title: 'Cannot remove somebody who holds the administrator role; remove the role first.',
            context: ['userId' => $userId],
        );
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain\Exception;

use Erpify\Iam\Identity\Domain\Enum\IdentityStatus;
use Erpify\Shared\ErrorContract\Domain\Exception\Conflict;
use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;

/**
 * Raised when a {@see \Erpify\Iam\Identity\Domain\Entity\User} is asked for a lifecycle transition its
 * current state does not allow (e.g. replacing the credential of an identity that has none).
 *
 * A {@see Conflict} (409), like {@see LastActiveAdministratorProtected}: a well-formed, authorized request
 * colliding with the aggregate's current state — the shape of an idempotent re-submit or a race on the
 * status-change use case — so the RFC 9457 pipeline surfaces a conflict the caller can reconcile, not a 500.
 */
final class InvalidIdentityTransition extends DomainException implements Conflict
{
    /**
     * For an act that needs the account to be in service: a person who never accepted an invitation has none yet, and
     * is refused everywhere already.
     */
    public static function notInService(IdentityStatus $status): self
    {
        return new self(
            type: 'invalid-identity-transition',
            title: \sprintf('An identity that is %s is not in service.', $status->value),
        );
    }

    public static function from(IdentityStatus $from, IdentityStatus $to): self
    {
        return new self(
            type: 'invalid-identity-transition',
            title: \sprintf('Cannot transition an identity from %s to %s.', $from->value, $to->value),
        );
    }
}

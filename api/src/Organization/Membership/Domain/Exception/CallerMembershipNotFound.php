<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Erpify\Shared\ErrorContract\Domain\Exception\NotFound;

/**
 * Raised when a read scoped to the caller's organization is asked by an identity with no membership — there
 * is no organization whose members could be listed — which the RFC 9457 pipeline maps to a 404 through the
 * {@see NotFound} marker.
 *
 * It carries no context: the only id at hand is the caller's own, a person's.
 */
final class CallerMembershipNotFound extends DomainException implements NotFound
{
    public const string TYPE = 'caller-membership-not-found';

    public static function forCaller(): self
    {
        return new self(
            type: self::TYPE,
            title: 'The caller belongs to no organization.',
        );
    }
}

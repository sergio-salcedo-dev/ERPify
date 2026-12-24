<?php

declare(strict_types=1);

namespace Erpify\Organization\Organization\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Erpify\Shared\ErrorContract\Domain\Exception\NotFound;

/**
 * Raised when the caller's organization cannot be read because the caller belongs to none — an identity with
 * no membership — which the RFC 9457 pipeline maps to a 404 through the {@see NotFound} marker.
 *
 * It carries no context: the only id at hand is the caller's own, a person's, and a 404 an operator has to
 * trace needs the request's correlation id rather than the subject's.
 */
final class OrganizationNotFound extends DomainException implements NotFound
{
    public const string TYPE = 'organization-not-found';

    public static function forCaller(): self
    {
        return new self(
            type: self::TYPE,
            title: 'The caller belongs to no organization.',
        );
    }
}

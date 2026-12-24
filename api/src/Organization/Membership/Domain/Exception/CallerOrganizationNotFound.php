<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Erpify\Shared\ErrorContract\Domain\Exception\NotFound;

/**
 * Raised when a read scoped to the caller's organization is asked by an identity with no membership — there
 * is no organization to read — which the RFC 9457 pipeline maps to a 404 through the {@see NotFound} marker.
 * Every such read answers this one type, whichever route asked.
 *
 * It carries no context: the only id at hand is the caller's own, a person's, and a 404 an operator has to
 * trace needs the request's correlation id rather than the subject's.
 */
final class CallerOrganizationNotFound extends DomainException implements NotFound
{
    public const string TYPE = 'organization-not-found';

    public static function create(): self
    {
        return new self(
            type: self::TYPE,
            title: 'The caller belongs to no organization.',
        );
    }
}

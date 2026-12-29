<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Audit\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Erpify\Shared\ErrorContract\Domain\Exception\RateLimited;

/**
 * As many exports as may run at once are running, the caller's own, their organization's or everybody's. The
 * rate-limit problem type, because the recovery is the same one, to try again later, but without `Retry-After`: a
 * place frees when an export ends, and nothing here can say when that is.
 */
final class AuditExportBusy extends DomainException implements RateLimited
{
    public const string TYPE = 'rate-limited';

    public static function forIdentity(): self
    {
        return new self(type: self::TYPE, title: 'Another export of yours is still running. Try again when it ends.');
    }

    public static function forOrganization(): self
    {
        return new self(
            type: self::TYPE,
            title: 'Another export of your organization is still running. Try again when it ends.',
        );
    }

    public static function forEveryone(): self
    {
        return new self(type: self::TYPE, title: 'Too many exports are running. Try again in a few minutes.');
    }
}

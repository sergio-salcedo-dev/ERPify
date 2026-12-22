<?php

declare(strict_types=1);

namespace Erpify\Shared\Http\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Erpify\Shared\ErrorContract\Domain\Exception\InvalidInput;
use Throwable;

/**
 * The client stopped sending before its body was complete.
 */
final class RequestBodyIncomplete extends DomainException implements InvalidInput
{
    public const string TYPE = 'invalid-input';

    public static function because(Throwable $cause): self
    {
        return new self(type: self::TYPE, title: 'The request body ended before it was complete.', previous: $cause);
    }
}

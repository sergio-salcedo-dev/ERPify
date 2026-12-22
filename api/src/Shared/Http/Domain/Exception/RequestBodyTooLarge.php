<?php

declare(strict_types=1);

namespace Erpify\Shared\Http\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\ContentTooLarge;
use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Throwable;

/**
 * A body that declared no length ran past the bound the edge sets on it.
 */
final class RequestBodyTooLarge extends DomainException implements ContentTooLarge
{
    public const string TYPE = 'content-too-large';

    public static function because(Throwable $cause): self
    {
        return new self(type: self::TYPE, title: 'The request body is too large.', previous: $cause);
    }
}

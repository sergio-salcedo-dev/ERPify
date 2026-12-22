<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Erpify\Shared\ErrorContract\Domain\Exception\LengthRequired;

/**
 * The evidence PUT arrived without a `Content-Length`. The declared length is what the bytes read are held against, so
 * a body without one is refused before the intent is claimed.
 */
final class ContentLengthRequired extends DomainException implements LengthRequired
{
    public const string TYPE = 'length-required';

    public static function create(): self
    {
        return new self(type: self::TYPE, title: 'The upload must declare its Content-Length.');
    }
}

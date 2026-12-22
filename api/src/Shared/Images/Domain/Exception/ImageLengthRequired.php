<?php

declare(strict_types=1);

namespace Erpify\Shared\Images\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Erpify\Shared\ErrorContract\Domain\Exception\LengthRequired;

/**
 * An image body arrived without a usable `Content-Length`, or with one that is not the number of bytes read. A
 * truncated image can still decode, so the declared length is what the bytes are held against before anything is
 * stored.
 */
final class ImageLengthRequired extends DomainException implements LengthRequired
{
    public const string TYPE = ImageProblemType::LENGTH_REQUIRED;

    public static function missing(): self
    {
        return new self(type: self::TYPE, title: 'The image upload must declare its Content-Length.');
    }

    public static function malformed(): self
    {
        return new self(type: self::TYPE, title: 'The image upload declares a Content-Length that is not a number.');
    }

    public static function notEqualToBytesRead(): self
    {
        return new self(type: self::TYPE, title: 'The image body is not as long as its Content-Length declares.');
    }
}

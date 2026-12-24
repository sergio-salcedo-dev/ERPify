<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Domain\Exception;

use Erpify\Documents\Document\Domain\Preview\PreviewPolicy;
use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Erpify\Shared\ErrorContract\Domain\Exception\InvalidInput;

/**
 * The page in the request target is not a whole number from one to {@see PreviewPolicy::MAX_PAGES}: a
 * request-target error, answered before any lookup, like a malformed id.
 */
final class InvalidPreviewPage extends DomainException implements InvalidInput
{
    public const string TYPE = 'invalid-preview-page';

    public static function create(): self
    {
        return new self(
            type: self::TYPE,
            title: 'The page must be a whole number from 1 to ' . PreviewPolicy::MAX_PAGES . '.',
        );
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Erpify\Shared\ErrorContract\Domain\Exception\ServiceUnavailable;

/**
 * The page could not be rendered now and may be later: the renderer is unreachable, busy, or failed mid-exchange,
 * or another request held the document's render for too long. Says nothing about the document. Carries no address.
 */
final class PreviewRendererUnavailable extends DomainException implements ServiceUnavailable
{
    public const string TYPE = 'preview-renderer-unavailable';

    public static function create(): self
    {
        return new self(type: self::TYPE, title: 'The preview cannot be rendered right now.');
    }
}

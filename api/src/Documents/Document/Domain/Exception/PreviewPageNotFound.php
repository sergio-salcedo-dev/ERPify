<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Erpify\Shared\ErrorContract\Domain\Exception\NotFound;

/**
 * The document has fewer pages than the one asked for. Distinct from {@see PreviewUnavailable} so a client paging
 * through a preview can tell "past the last page" from "no preview at all".
 */
final class PreviewPageNotFound extends DomainException implements NotFound
{
    public const string TYPE = 'preview-page-not-found';

    public static function create(): self
    {
        return new self(type: self::TYPE, title: 'The document has no such page.');
    }
}

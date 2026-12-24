<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Erpify\Shared\ErrorContract\Domain\Exception\NotFound;

/**
 * The document has no preview: it is not a PDF, or the renderer could not turn it into a page (damaged, encrypted,
 * or past a rendering limit). A property of the document, not of the request, so a retry answers the same; the
 * original itself stays readable through its own route. The answer does not say which of the causes applied — the
 * reason is for the log, and travels as {@see reason()}, never in the response.
 */
final class PreviewUnavailable extends DomainException implements NotFound
{
    public const string TYPE = 'preview-unavailable';

    public const string REASON_NOT_A_PDF = 'not-a-pdf';

    public const string REASON_NOT_RENDERABLE = 'not-renderable';

    public const string REASON_LIMIT_EXCEEDED = 'limit-exceeded';

    public const string REASON_NOT_AN_IMAGE = 'rendering-not-an-image';

    private string $reason = self::REASON_NOT_RENDERABLE;

    public static function because(string $reason): self
    {
        $exception = new self(type: self::TYPE, title: 'This document has no preview.');
        $exception->reason = $reason;

        return $exception;
    }

    public function reason(): string
    {
        return $this->reason;
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Infrastructure\Preview;

use Erpify\Documents\Document\Domain\Exception\PreviewPageNotFound;
use Erpify\Documents\Document\Domain\Exception\PreviewRendererUnavailable;
use Erpify\Documents\Document\Domain\Exception\PreviewUnavailable;
use Erpify\Documents\Document\Domain\Preview\PageRendering;
use Erpify\Documents\Document\Domain\Preview\PreviewPolicy;
use Override;

/**
 * One exchange with the renderer after its request header: the original, the commit byte, the answer. The answer is
 * a status the renderer chose from a closed set and, for a rendered page, a length it is held to before a byte of
 * the body is read.
 */
final class SidecarPageRendering implements PageRendering
{
    private const string COMMIT = "\x01";

    private const string ANSWER_MAGIC = 'ERPA';

    private const int ANSWER_HEADER_BYTES = 9;

    private const int STATUS_OK = 0;

    private const int STATUS_PAGE_OUT_OF_RANGE = 2;

    private const int STATUS_NOT_RENDERABLE = 3;

    private const int STATUS_LIMIT_EXCEEDED = 4;

    private bool $ended = false;

    public function __construct(
        private readonly RendererSocket $socket,
    ) {
    }

    #[Override]
    public function write(string $bytes): bool
    {
        return !$this->ended && $this->socket->send($bytes);
    }

    #[Override]
    public function render(): string
    {
        if ($this->ended) {
            throw PreviewRendererUnavailable::create();
        }

        try {
            if (!$this->socket->send(self::COMMIT)) {
                throw PreviewRendererUnavailable::create();
            }

            $header = $this->socket->receive(self::ANSWER_HEADER_BYTES, PreviewPolicy::ANSWER_TIMEOUT_SECONDS);

            if (null === $header || !\str_starts_with($header, self::ANSWER_MAGIC)) {
                throw PreviewRendererUnavailable::create();
            }

            /** @var array{status: int, length: int} $answer */
            $answer = \unpack('Cstatus/Nlength', \substr($header, \strlen(self::ANSWER_MAGIC)));

            return match ($answer['status']) {
                self::STATUS_OK => $this->body($answer['length']),
                self::STATUS_PAGE_OUT_OF_RANGE => throw PreviewPageNotFound::create(),
                self::STATUS_NOT_RENDERABLE => throw PreviewUnavailable::because(
                    PreviewUnavailable::REASON_NOT_RENDERABLE,
                ),
                self::STATUS_LIMIT_EXCEEDED => throw PreviewUnavailable::because(
                    PreviewUnavailable::REASON_LIMIT_EXCEEDED,
                ),
                default => throw PreviewRendererUnavailable::create(),
            };
        } finally {
            $this->abandon();
        }
    }

    #[Override]
    public function abandon(): void
    {
        if (!$this->ended) {
            $this->ended = true;
            $this->socket->close();
        }
    }

    private function body(int $length): string
    {
        if ($length < 1 || $length > PreviewPolicy::MAX_RENDERED_BYTES) {
            throw PreviewRendererUnavailable::create();
        }

        return $this->socket->receive($length, PreviewPolicy::CONNECT_TIMEOUT_SECONDS * 2)
            ?? throw PreviewRendererUnavailable::create();
    }
}

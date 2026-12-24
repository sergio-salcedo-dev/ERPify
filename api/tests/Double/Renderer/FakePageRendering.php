<?php

declare(strict_types=1);

namespace Erpify\Tests\Double\Renderer;

use Closure;
use Erpify\Documents\Document\Domain\Exception\PreviewPageNotFound;
use Erpify\Documents\Document\Domain\Exception\PreviewUnavailable;
use Erpify\Documents\Document\Domain\Preview\PageRendering;
use Override;

/**
 * One rendering of {@see FakePageRenderer}: it counts what it is sent and ends the way the renderer was scripted to.
 */
final readonly class FakePageRendering implements PageRendering
{
    /**
     * @param (Closure(): void)|null   $beforeAnswer
     * @param Closure(int, bool): void $count
     */
    public function __construct(
        private int $page,
        private string $mode,
        private int $pages,
        private ?Closure $beforeAnswer,
        private Closure $count,
    ) {
    }

    #[Override]
    public function write(string $bytes): bool
    {
        if ('refuse-bytes' === $this->mode) {
            return false;
        }

        ($this->count)(\strlen($bytes), false);

        return true;
    }

    #[Override]
    public function render(): string
    {
        if ($this->beforeAnswer instanceof Closure) {
            ($this->beforeAnswer)();
        }

        if ($this->page > $this->pages) {
            throw PreviewPageNotFound::create();
        }

        ($this->count)(0, true);

        return match ($this->mode) {
            'not-renderable' => throw PreviewUnavailable::because(PreviewUnavailable::REASON_NOT_RENDERABLE),
            'limit' => throw PreviewUnavailable::because(PreviewUnavailable::REASON_LIMIT_EXCEEDED),
            'garbage' => '<html><script>alert(1)</script></html>',
            default => FakePageRenderer::pageImage($this->page),
        };
    }

    #[Override]
    public function abandon(): void
    {
    }
}

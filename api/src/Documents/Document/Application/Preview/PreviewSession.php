<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Application\Preview;

use Erpify\Documents\Document\Application\Read\RunningDigest;
use Erpify\Documents\Document\Domain\Exception\PreviewRendererUnavailable;
use Erpify\Documents\Document\Domain\Preview\PageRenderer;
use Erpify\Documents\Document\Domain\Preview\PageRendering;
use Erpify\Documents\Document\Domain\Preview\PreviewPolicy;

/**
 * The sink one unseal writes an original into on its way to the renderer, and the memory of why it stopped: the
 * stream it sits behind reports a refused write as zero bytes and carries no reason across, so the reason is kept
 * here for the caller to read once the unseal has ended.
 *
 * Nothing is sent until the first chunk has been seen to start like a PDF, so an original of any other kind never
 * leaves the process. Every byte sent is also hashed and counted, and a stream that passes the row's size stops
 * there rather than being sent to its end.
 */
final class PreviewSession
{
    private ?PageRendering $rendering = null;

    private ?PreviewRendererUnavailable $unavailable = null;

    private bool $notAPdf = false;

    private bool $overran = false;

    private readonly RunningDigest $running;

    public function __construct(
        private readonly PageRenderer $renderer,
        private readonly int $page,
        private readonly int $sizeBytes,
    ) {
        $this->running = new RunningDigest();
    }

    public function accept(string $bytes): bool
    {
        if (!$this->rendering instanceof PageRendering && !$this->begin($bytes)) {
            return false;
        }

        $this->running->update($bytes);

        if ($this->running->size() > $this->sizeBytes) {
            $this->overran = true;

            return false;
        }

        return $this->rendering instanceof PageRendering && $this->rendering->write($bytes);
    }

    /** Whether the unseal ended before the renderer was opened because the original does not start like a PDF. */
    public function notAPdf(): bool
    {
        return $this->notAPdf || (!$this->rendering instanceof PageRendering
            && !$this->unavailable instanceof PreviewRendererUnavailable);
    }

    public function unavailable(): ?PreviewRendererUnavailable
    {
        return $this->unavailable;
    }

    public function overran(): bool
    {
        return $this->overran;
    }

    public function sizeMatches(): bool
    {
        return $this->running->size() === $this->sizeBytes;
    }

    public function digestMatches(string $digest): bool
    {
        return $this->running->digestMatches($digest);
    }

    public function rendering(): ?PageRendering
    {
        return $this->rendering;
    }

    public function abandon(): void
    {
        $this->rendering?->abandon();
    }

    private function begin(string $firstBytes): bool
    {
        if (!\str_starts_with($firstBytes, PreviewPolicy::PDF_SIGNATURE)) {
            $this->notAPdf = true;

            return false;
        }

        try {
            $this->rendering = $this->renderer->open($this->page, $this->sizeBytes);
        } catch (PreviewRendererUnavailable $unavailable) {
            $this->unavailable = $unavailable;

            return false;
        }

        return true;
    }
}

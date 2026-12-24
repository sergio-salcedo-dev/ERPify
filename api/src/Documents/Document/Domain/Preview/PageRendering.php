<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Domain\Preview;

use Erpify\Documents\Document\Domain\Exception\PreviewPageNotFound;
use Erpify\Documents\Document\Domain\Exception\PreviewRendererUnavailable;
use Erpify\Documents\Document\Domain\Exception\PreviewUnavailable;

/**
 * One rendering in progress: the original goes in through {@see write()}, and exactly one of {@see render()} and
 * {@see abandon()} ends it. The renderer keeps nothing of an abandoned rendering and renders nothing of it.
 */
interface PageRendering
{
    /**
     * Sends the next bytes of the original.
     *
     * @return bool false when the renderer stopped taking them; {@see render()} then says why
     */
    public function write(string $bytes): bool;

    /**
     * States that what was written is the whole original and answers the rendered page, a raster image.
     *
     * @throws PreviewPageNotFound        when the document has no such page
     * @throws PreviewUnavailable         when the original cannot be rendered, or rendering it passed a limit
     * @throws PreviewRendererUnavailable when the exchange failed or the renderer gave no usable answer
     */
    public function render(): string;

    /** Ends the rendering without asking for the page. Safe to call more than once, and after {@see render()}. */
    public function abandon(): void;
}

<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Domain\Preview;

use Erpify\Documents\Document\Domain\Exception\PreviewRendererUnavailable;

/**
 * The renderer of one page of a document, as a port. It is writer-driven like the malware scanner, and for the same
 * reason: unsealing produces the plaintext in chunks that cannot be paused, so the caller opens a
 * {@see PageRendering}, writes the original into it as it is produced, and asks for the page only once it has
 * checked what it wrote.
 */
interface PageRenderer
{
    /**
     * Opens one rendering of page `$page` (from one) of an original of exactly `$sizeBytes` bytes. Nothing of the
     * original has been sent when this returns.
     *
     * @throws PreviewRendererUnavailable when the renderer cannot be reached or is rendering as much as it takes
     */
    public function open(int $page, int $sizeBytes): PageRendering;
}

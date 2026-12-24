<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Domain\Preview;

use Erpify\Documents\Document\Domain\Exception\PreviewRendererUnavailable;

/**
 * Who may render now: one render per document, and at most {@see PreviewPolicy::MAX_CONCURRENT_RENDERS} across
 * all documents. A first view is expensive (the whole original is unsealed and sent to the renderer) and holds a
 * server thread for its length, so a second request for the same document waits briefly for the first and then
 * finds its page kept, and a request over the global bound is refused at once rather than queued. It orders renders
 * only; the erasure never takes it, and what keeps a page from being kept twice is the row's unique constraint.
 */
interface PreviewRenderLock
{
    /**
     * Runs `$work` while holding the document's render lock and one of the global render places, waiting up to
     * {@see PreviewPolicy::LOCK_WAIT_SECONDS} for a holder of the document to finish and not at all for a place.
     * `$work` must open no transaction of its own around the whole call: the lock is not a transaction's.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @throws PreviewRendererUnavailable when the wait ran out or every place is taken, so the caller retries later
     *
     * @return T
     */
    public function whileHolding(string $documentId, callable $work): mixed;
}

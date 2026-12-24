<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Domain\Preview;

use Erpify\Documents\Document\Domain\Exception\PreviewRendererUnavailable;

/**
 * One render per document at a time. A first view of a page is expensive (the whole original is unsealed and sent
 * to the renderer), so two requests for the same document must not both pay it: the second waits for the first and
 * then finds its page already kept. It orders renders only; the erasure never takes it, and what keeps a page from
 * being kept twice is the row's unique constraint, not this.
 */
interface PreviewRenderLock
{
    /**
     * Runs `$work` while holding the document's render lock, waiting up to
     * {@see PreviewPolicy::LOCK_WAIT_SECONDS} for a holder to finish. `$work` must open no transaction of its own
     * around the whole call: the lock is not a transaction's.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @throws PreviewRendererUnavailable when the wait ran out, so the caller retries later
     *
     * @return T
     */
    public function whileHolding(string $documentId, callable $work): mixed;
}

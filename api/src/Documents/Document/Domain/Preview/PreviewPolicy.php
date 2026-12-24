<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Domain\Preview;

use Erpify\Documents\Document\Domain\UploadLimits;

/**
 * The bounds of a page preview. The first five are the renderer's own (`renderer/render_server.py`), repeated here
 * because the API refuses on them before it opens a socket; `DocumentRendererGateTest` holds the two files equal.
 */
final class PreviewPolicy
{
    /** A document is previewed by its first pages only; a later page has no preview. */
    public const int MAX_PAGES = 10;

    /** The largest original the renderer accepts: every accepted original. */
    public const int MAX_INPUT_BYTES = UploadLimits::MAX_ORIGINAL_BYTES;

    /** The largest rendered page the renderer answers, below the images pipeline's own input ceiling. */
    public const int MAX_RENDERED_BYTES = 16_777_216;

    /** Seconds the renderer gives poppler to describe the file, and then to render the page. */
    public const int RENDERER_INSPECT_SECONDS = 10;

    public const int RENDERER_RENDER_SECONDS = 20;

    /** What a PDF starts with. Checked on the first plaintext chunk, before any byte leaves the process. */
    public const string PDF_SIGNATURE = '%PDF-';

    public const int CONNECT_TIMEOUT_SECONDS = 5;

    /** Seconds the answer is waited for once the PDF is committed: both renderer budgets, plus a margin. */
    public const int ANSWER_TIMEOUT_SECONDS = self::RENDERER_INSPECT_SECONDS + self::RENDERER_RENDER_SECONDS + 10;

    /**
     * Seconds a first view waits for another request that is rendering the same document before it is told to come
     * back. Short on purpose: a waiter holds a server thread, and a render of a large original outlasts any wait
     * worth holding one for.
     */
    public const int LOCK_WAIT_SECONDS = 2;

    /**
     * How many first views may render at once, across every document. The renderer's own two render slots, and well
     * under half the server's threads, so previews cannot occupy the pool the rest of the API answers from.
     */
    public const int MAX_CONCURRENT_RENDERS = 2;

    /** What `Retry-After` says on a preview that cannot be rendered now. */
    public const int RETRY_AFTER_SECONDS = 5;

    /** Wall-clock seconds one preview request may take: the wait for the lock, then its own unseal and render. */
    public const int REQUEST_BUDGET_SECONDS = 120;

    private function __construct()
    {
    }
}

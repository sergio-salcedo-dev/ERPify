<?php

declare(strict_types=1);

namespace Erpify\Shared\Http\Infrastructure\Upload;

/**
 * PHP's time limit for the request being served, restarted from zero at every call. Reading a body at the client's pace
 * needs it re-armed as the body arrives. What is armed outlives the request on a worker thread, which
 * {@see RestoreTimeLimitListener} undoes.
 */
interface RequestTimeLimit
{
    /**
     * Seconds a read of the body is armed past the reader's own deadline. More than the edge waits for a stalled body
     * (`request_body_timeout` in `api/frankenphp/Caddyfile`): the stall then ends as an exception the application can
     * classify, where an expired limit is a fatal error that skips every `catch` and `finally` and restarts the worker.
     */
    public const int BODY_READ_MARGIN_SECONDS = 30;

    public function arm(int $seconds): void;

    /** Back to the limit the server is configured with. */
    public function restore(): void;
}

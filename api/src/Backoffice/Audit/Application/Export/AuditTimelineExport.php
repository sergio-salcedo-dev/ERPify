<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Audit\Application\Export;

use Closure;

/**
 * An export that was measured and audited: its exact size, for the response's `Content-Length`, and the walk that
 * sends it. The caller sends the headers first and then calls {@see sendTo()} once.
 */
final readonly class AuditTimelineExport
{
    /**
     * @param Closure(callable(string): void): void $send
     */
    public function __construct(
        public int $sizeBytes,
        private Closure $send,
    ) {
    }

    /**
     * Emits the file piece by piece. A failure on the way is reported and ends it short of {@see $sizeBytes}.
     *
     * @param callable(string): void $emit
     */
    public function sendTo(callable $emit): void
    {
        ($this->send)($emit);
    }
}

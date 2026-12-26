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
     * @param Closure(callable(string): void): bool $send
     */
    public function __construct(
        public int $sizeBytes,
        private Closure $send,
    ) {
    }

    /**
     * @param callable(string): void $emit
     *
     * @return bool whether the whole file was emitted; false means the body ended before its declared size
     */
    public function sendTo(callable $emit): bool
    {
        return ($this->send)($emit);
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Shared\Correlation\Application;

/**
 * The correlation id of the unit of work in flight: the one value a log record, an `audit_log` row, an
 * `event_store` row and a queued message share, so that everything one action caused can be read back as
 * one trail.
 *
 * The unit of work is whichever of these is running: an HTTP request, the delivery of a message by a
 * worker (which carries the id of whatever published it, so a queued consequence keeps the id of the
 * request that caused it), or — with neither — the process itself, as for a console command.
 *
 * The id is minted by the server and names an act, never a person: it is not derived from an identity, a
 * session or anything a caller supplies, which is what lets it rest in sinks no erasure reaches.
 */
interface CorrelationContext
{
    /**
     * A canonical lowercase UUIDv7. Never empty: with no request and no delivery in flight the context
     * mints one and keeps answering it until the process is reset.
     */
    public function current(): string;
}

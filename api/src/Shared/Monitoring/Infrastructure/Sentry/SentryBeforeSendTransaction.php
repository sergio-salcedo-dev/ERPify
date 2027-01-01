<?php

declare(strict_types=1);

namespace Erpify\Shared\Monitoring\Infrastructure\Sentry;

use Erpify\Shared\Correlation\Application\CorrelationContext;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Sentry\Event;

/**
 * `before_send_transaction`: a performance transaction is a second event stream, and `before_send` never sees
 * it. Its request URL, query string and trace data carry the query of every traced request — on the evidence
 * PUT, the caller's original filename — into a third-party sink with retention of its own, so the same URI
 * vocabulary is applied here as on the error path, and the scope's `extra`, which holds the command line, gets the
 * same scrub. Nothing is dropped: a transaction is not an error and the
 * filter's rules do not apply to it. It leaves with the same `correlation_id` tag an error event carries, so
 * a slow request can be joined to its records.
 */
final readonly class SentryBeforeSendTransaction
{
    public function __construct(
        private SentryEventScrubber $scrubber,
        private CorrelationContext $correlation,
        private ScopedTenantContext $tenant,
    ) {
    }

    public function __invoke(Event $event): Event
    {
        $scrubbed = $this->scrubber->scrubTransaction($event);
        $scrubbed->setTag(SentryBeforeSend::CORRELATION_TAG, $this->correlation->current());
        SentryBeforeSend::tagOrganization($scrubbed, $this->tenant);

        return $scrubbed;
    }
}

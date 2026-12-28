<?php

declare(strict_types=1);

namespace Erpify\Shared\Monitoring\Infrastructure\Sentry;

use Erpify\Shared\Correlation\Application\CorrelationContext;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Sentry\Event;
use Sentry\EventHint;

/**
 * Sentry `before_send` composition root (wired in `config/packages/sentry.yaml`). Runs the
 * {@see SentryEventFilter} first: if it drops the event (an expected 4xx client error) nothing is
 * sent and no scrubbing is needed; otherwise the kept event is handed to
 * {@see SentryEventScrubber} for defense-in-depth PII redaction before transmission, and leaves tagged
 * with the correlation id of the unit of work that raised it — the request's, or the delivery's when a
 * worker raised it — so an event can be joined to the log records and the audit rows of the same act. The
 * organization that unit of work acts for is a second tag, absent when it acts for none.
 *
 * @api Consumed by the SentryBundle via the `before_send` service reference in sentry.yaml,
 *      which static analysis cannot trace — an entry point, not dead code.
 */
final readonly class SentryBeforeSend
{
    public const string CORRELATION_TAG = 'correlation_id';

    public const string ORGANIZATION_TAG = 'organization_id';

    public function __construct(
        private SentryEventFilter $filter,
        private SentryEventScrubber $scrubber,
        private CorrelationContext $correlation,
        private ScopedTenantContext $tenant,
    ) {
    }

    public function __invoke(Event $event, ?EventHint $hint): ?Event
    {
        $kept = ($this->filter)($event, $hint);

        if (!$kept instanceof Event) {
            return null;
        }

        $scrubbed = ($this->scrubber)($kept);
        $scrubbed->setTag(self::CORRELATION_TAG, $this->correlation->current());

        self::tagOrganization($scrubbed, $this->tenant);

        return $scrubbed;
    }

    public static function tagOrganization(Event $event, ScopedTenantContext $tenant): void
    {
        $organizationId = $tenant->organizationIdIfAny();

        if (null !== $organizationId) {
            $event->setTag(self::ORGANIZATION_TAG, $organizationId);
        }
    }
}

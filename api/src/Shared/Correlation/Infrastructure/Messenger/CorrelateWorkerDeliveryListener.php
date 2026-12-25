<?php

declare(strict_types=1);

namespace Erpify\Shared\Correlation\Infrastructure\Messenger;

use Erpify\Shared\Correlation\Infrastructure\ScopedCorrelationContext;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;

/**
 * Opens the correlation scope of a delivery when a worker receives a message and closes it once the worker
 * is done with that message, whatever the outcome.
 *
 * The scope follows the worker's events rather than a bus middleware because the work a delivery causes
 * does not end where the middleware stack unwinds: the retry decision, the hand-over to the failure queue,
 * the error report and the containment of a transaction the handler leaked all run after the bus has
 * returned, and each of them writes a record that belongs to the message. A middleware would have closed
 * the scope before any of them ran.
 *
 * The id the delivery runs under is put back on the envelope when the envelope did not already carry it:
 * a message that arrived with no stamp, or with one that is not a canonical id. The worker reads the
 * envelope back from the event, so a delivery that fails before the bus could stamp it — in a middleware
 * ahead of the stamping one — still retries and dead-letters under the id its failure was recorded with.
 *
 * `WorkerRunningEvent` follows every delivery — handled, failed or rejected — so it is the one closing
 * point that needs no list of outcomes. A message handled in process (unrouted, or routed to `sync`) goes
 * through no worker and needs no scope of its own: it runs inside its publisher's.
 */
final readonly class CorrelateWorkerDeliveryListener
{
    /**
     * Ahead of every listener of the delivery that can write a record. Only the clock initialiser runs
     * earlier, and it writes none.
     */
    public const int RECEIVED_PRIORITY = 1024;

    /**
     * Below every application listener of the worker moving on — the transaction boundary reports a
     * leaked transaction there, about this delivery — and above Messenger's service reset (-1024).
     */
    public const int RUNNING_PRIORITY = -1000;

    public function __construct(private ScopedCorrelationContext $correlation)
    {
    }

    #[AsEventListener(event: WorkerMessageReceivedEvent::class, priority: self::RECEIVED_PRIORITY)]
    public function onReceived(WorkerMessageReceivedEvent $event): void
    {
        $carried = $event->getEnvelope()->last(CorrelationIdStamp::class)?->correlationId;
        $current = $this->correlation->enterDelivery($carried);

        if ($current !== $carried) {
            $event->addStamps(new CorrelationIdStamp($current));
        }
    }

    #[AsEventListener(event: WorkerRunningEvent::class, priority: self::RUNNING_PRIORITY)]
    public function onRunning(): void
    {
        $this->correlation->leaveDelivery();
    }
}

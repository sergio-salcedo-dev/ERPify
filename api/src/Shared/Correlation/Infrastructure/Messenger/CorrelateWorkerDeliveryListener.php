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
 * does not end where the middleware stack unwinds: the retry decision, the hand-over to the failure queue
 * and the error report all run on the failure event, after the bus has returned, and each of them writes
 * a record that belongs to the message. A middleware would have closed the scope before any of them ran.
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

    public function __construct(private ScopedCorrelationContext $correlation)
    {
    }

    #[AsEventListener(event: WorkerMessageReceivedEvent::class, priority: self::RECEIVED_PRIORITY)]
    public function onReceived(WorkerMessageReceivedEvent $event): void
    {
        $this->correlation->enterDelivery($event->getEnvelope()->last(CorrelationIdStamp::class)?->correlationId);
    }

    #[AsEventListener(event: WorkerRunningEvent::class)]
    public function onRunning(): void
    {
        $this->correlation->leaveDelivery();
    }
}

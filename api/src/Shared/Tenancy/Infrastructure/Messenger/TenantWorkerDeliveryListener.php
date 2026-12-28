<?php

declare(strict_types=1);

namespace Erpify\Shared\Tenancy\Infrastructure\Messenger;

use Erpify\Shared\Correlation\Infrastructure\Messenger\CorrelateWorkerDeliveryListener;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;

/**
 * Opens the tenant of a delivery from the message's stamp when a worker receives it, and closes it once the
 * worker is done with that message, whatever the outcome.
 *
 * It follows the worker's events for the reason {@see CorrelateWorkerDeliveryListener} does: the retry
 * decision, the hand-over to the failure queue and the error report run after the bus has returned, and each
 * writes a record that belongs to the message's organization.
 *
 * Every delivery enters, the unstamped one with no organization, so none runs under the one before it. A stamp
 * that is not a UUID was not written by this application and counts as none.
 */
final readonly class TenantWorkerDeliveryListener
{
    /**
     * Just inside the correlation scope at both ends, so a record written while the tenant changes hands is
     * still correlated.
     */
    public const int RECEIVED_PRIORITY = CorrelateWorkerDeliveryListener::RECEIVED_PRIORITY - 1;

    public const int RUNNING_PRIORITY = CorrelateWorkerDeliveryListener::RUNNING_PRIORITY + 1;

    public function __construct(private ScopedTenantContext $tenant)
    {
    }

    #[AsEventListener(event: WorkerMessageReceivedEvent::class, priority: self::RECEIVED_PRIORITY)]
    public function onReceived(WorkerMessageReceivedEvent $event): void
    {
        $carried = $event->getEnvelope()->last(TenantStamp::class)?->organizationId;

        $this->tenant->enter(null !== $carried && Uuid::isValid($carried) ? $carried : null);
    }

    #[AsEventListener(event: WorkerRunningEvent::class, priority: self::RUNNING_PRIORITY)]
    public function onRunning(): void
    {
        $this->tenant->leave();
    }
}

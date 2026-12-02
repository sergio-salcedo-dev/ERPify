<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance;

use Erpify\Iam\Identity\Application\DeliverOwedAdministratorAlerts;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Runs the delivery of the administrators' owed alerts on each scheduled tick. A pure edge: the sweep owns the policy
 * and the clock. A message of its own rather than a second call in another sweep's handler, for the reason
 * {@see AlertAdministratorsOfLockoutsHandler} gives: a failed commit closes the shared EntityManager.
 */
#[AsMessageHandler]
final readonly class DeliverOwedAdministratorAlertsHandler
{
    public function __construct(private DeliverOwedAdministratorAlerts $alerts)
    {
    }

    public function __invoke(DeliverOwedAdministratorAlertsMessage $message): void
    {
        unset($message);

        $this->alerts->deliver();
    }
}

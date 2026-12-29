<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance;

use Erpify\Iam\Identity\Application\AlertAdministratorsOfLockouts;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Works out, on each scheduled tick, whose administrators are owed an alert of a lockout. A pure edge: the sweep owns
 * the policy and the clock.
 *
 * A message of its own rather than a second call in {@see NotifyLockedIdentitiesHandler}: both sweeps write
 * `identity_user` through the one EntityManager, and a failed commit closes it, so a fault in the owners' sweep would
 * otherwise silence the administrators for as long as it lasts. The worker resets its services between messages.
 */
#[AsMessageHandler]
final readonly class AlertAdministratorsOfLockoutsHandler
{
    public function __construct(private AlertAdministratorsOfLockouts $alerts)
    {
    }

    public function __invoke(AlertAdministratorsOfLockoutsMessage $message): void
    {
        unset($message);

        $this->alerts->oweAlerts();
    }
}

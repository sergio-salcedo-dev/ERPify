<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance;

/**
 * Scheduler tick that delivers the alerts the other administrators are owed. Empty for the reason
 * {@see NotifyLockedIdentitiesMessage} gives: the sweep reads its rows inside the handler, so nothing about a person is
 * ever written to a transport.
 */
final readonly class DeliverOwedAdministratorAlertsMessage
{
}

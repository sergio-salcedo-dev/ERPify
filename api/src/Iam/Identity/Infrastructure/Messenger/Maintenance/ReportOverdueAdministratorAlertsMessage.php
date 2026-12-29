<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance;

/**
 * Scheduler tick that asks whether the alert owed to administrators for the longest is overdue. Empty for the reason
 * {@see NotifyLockedIdentitiesMessage} gives.
 */
final readonly class ReportOverdueAdministratorAlertsMessage
{
}

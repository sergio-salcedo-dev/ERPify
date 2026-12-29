<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance;

/**
 * Scheduler tick that asks whether any security notice has reached nobody for a day or more. Empty for the reason
 * {@see NotifyLockedIdentitiesMessage} gives.
 */
final readonly class ReportOverdueNoticesMessage
{
}

<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance;

/**
 * Scheduler tick that triggers the second-step notice sweep. Empty for the reason
 * {@see NotifyLockedIdentitiesMessage} gives: the sweep resolves its subjects inside the handler, so nothing about a
 * person is ever written to a transport.
 */
final readonly class NotifySecondStepNoticesMessage
{
}

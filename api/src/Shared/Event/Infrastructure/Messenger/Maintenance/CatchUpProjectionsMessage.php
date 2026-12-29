<?php

declare(strict_types=1);

namespace Erpify\Shared\Event\Infrastructure\Messenger\Maintenance;

/**
 * Scheduler tick that catches the projections up with the log. An event held back behind a transaction still open when
 * it was delivered has no delivery left to project it; without this it would wait for the next event of anybody.
 */
final readonly class CatchUpProjectionsMessage
{
}

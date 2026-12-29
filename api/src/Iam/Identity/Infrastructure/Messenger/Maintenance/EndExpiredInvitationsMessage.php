<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance;

/**
 * Scheduler tick that ends the invitations nobody accepted in time. It carries no parameters: the window is
 * {@see \Erpify\Iam\Invitation\Application\EndExpiredInvitations}'s.
 */
final readonly class EndExpiredInvitationsMessage
{
}

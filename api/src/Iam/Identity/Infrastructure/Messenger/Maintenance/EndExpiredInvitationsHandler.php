<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance;

use Erpify\Iam\Invitation\Application\EndExpiredInvitations;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Silent, like the session prune beside it: it reports nothing somebody has to repair, and a failure propagates to the
 * worker's own log. It is here because the schedule is, and reaches the invitations through the use case they publish.
 */
#[AsMessageHandler]
final readonly class EndExpiredInvitationsHandler
{
    public function __construct(private EndExpiredInvitations $endExpiredInvitations)
    {
    }

    public function __invoke(EndExpiredInvitationsMessage $message): void
    {
        unset($message);

        $this->endExpiredInvitations->end();
    }
}

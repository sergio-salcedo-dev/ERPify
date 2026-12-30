<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Application;

use DateInterval;
use Erpify\Iam\Invitation\Domain\Repository\ExpiredInvitations;
use Erpify\Shared\Clock\Domain\Clock;

/**
 * How long an address nobody answered from is kept. A pending invitation carries the address of somebody who may never
 * have heard of the organization, and a link that lapsed does not end it: it stays in the register, where an
 * administrator can send it again. Once the window is over it ends by itself and the address goes.
 *
 * The window is a month because it is the administrators' to act in, not the link's.
 */
final readonly class EndExpiredInvitations
{
    private const string RETENTION = 'P30D';

    public function __construct(
        private ExpiredInvitations $invitations,
        private Clock $clock,
    ) {
    }

    /**
     * @return int how many were ended
     */
    public function end(): int
    {
        return $this->invitations->endLapsedBefore($this->clock->now()->sub(new DateInterval(self::RETENTION)));
    }
}

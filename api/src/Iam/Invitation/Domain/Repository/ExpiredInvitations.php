<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Domain\Repository;

use DateTimeImmutable;
use UnexpectedValueException;

/**
 * The invitations of every organization that nobody accepted in time, for the sweep that ends them.
 *
 * Apart from {@see InvitationRepository} because it acts for nobody: every other statement on the table is about one
 * invitation, one person or one address.
 */
interface ExpiredInvitations
{
    /**
     * Ends the pending invitations whose link lapsed before `$before`, and with that drops the address and the roles
     * they carry. Idempotent: a second pass at the same instant ends none and returns 0.
     *
     * @throws UnexpectedValueException when the store yields no affected-row count
     *
     * @return int how many were ended
     */
    public function endLapsedBefore(DateTimeImmutable $before): int;
}

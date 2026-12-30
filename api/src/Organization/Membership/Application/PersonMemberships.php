<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Application;

use Erpify\Shared\Uuid\Domain\InvalidUuidException;

/**
 * Every membership of one person, with the name of its organization: what they choose from.
 *
 * It answers across organizations, so the person has to be one the caller has proven, by a session or by a credential,
 * and the answer is for them alone: which other organizations somebody belongs to is told to nobody else.
 */
interface PersonMemberships
{
    /**
     * @throws InvalidUuidException when the id is not a well-formed UUID
     *
     * @return list<HeldMembership> the oldest first
     */
    public function of(string $userId): array;
}

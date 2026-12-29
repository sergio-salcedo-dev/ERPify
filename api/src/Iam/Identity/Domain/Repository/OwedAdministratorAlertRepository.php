<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain\Repository;

use DateTimeImmutable;
use Erpify\Iam\Identity\Domain\Entity\OwedAdministratorAlert;

/**
 * Lifecycle port for {@see OwedAdministratorAlert}.
 *
 * {@see owe()} writes inside the caller's unit of work and is called with the identity's row already held, so an
 * erasure, which takes that row first, either sees the new row and deletes it or runs entirely before it.
 */
interface OwedAdministratorAlertRepository
{
    /** Records `$alert` in the caller's unit of work. */
    public function owe(OwedAdministratorAlert $alert): void;

    /** Persists what changed on an alert {@see due()} or {@see oldest()} returned. */
    public function save(OwedAdministratorAlert $alert): void;

    /** Discharges `$alert`; a row an erasure deleted first is no fault. */
    public function remove(OwedAdministratorAlert $alert): void;

    /**
     * At most `$limit` alerts due at `$now`, earliest due first, so a row that keeps failing moves behind the ones
     * that have not been tried.
     *
     * @return list<OwedAdministratorAlert>
     */
    public function due(DateTimeImmutable $now, int $limit): array;

    /** The alert owed for the longest, due or put off, or `null` when none is owed. */
    public function oldest(): ?OwedAdministratorAlert;

    /**
     * Deletes every alert owed about `$userId`, for the identity erasure.
     *
     * @return int the number of rows deleted
     */
    public function deleteAllForUser(string $userId): int;
}

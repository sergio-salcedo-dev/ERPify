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

    /** Persists what changed on an alert read from here. */
    public function save(OwedAdministratorAlert $alert): void;

    /** Discharges `$alert`; a row an erasure deleted first is no fault. */
    public function remove(OwedAdministratorAlert $alert): void;

    /**
     * At most `$limit` alerts due at `$now` that name their organization: the earliest due of each organization, then
     * the second of each, so one that owes many leaves room for the others. A row that keeps failing moves behind the
     * ones of its organization that have not been tried.
     *
     * @return list<OwedAdministratorAlert>
     */
    public function due(DateTimeImmutable $now, int $limit): array;

    /**
     * At most `$limit` alerts due at `$now` that name no organization yet, earliest due first.
     *
     * @return list<OwedAdministratorAlert>
     */
    public function dueOfNoOrganization(DateTimeImmutable $now, int $limit): array;

    /**
     * `$alert` as it stands now, with its row held until the caller's unit of work ends, or `null` when it is gone.
     */
    public function refreshForUpdate(OwedAdministratorAlert $alert): ?OwedAdministratorAlert;

    /**
     * The alert of `$userId`'s sign-in lockouts `$organizationId` is still owed, with its row held until the caller's
     * unit of work ends, or `null` when there is none.
     */
    public function ofLockoutsForUpdate(string $userId, string $organizationId): ?OwedAdministratorAlert;

    /**
     * Deletes every alert owed about `$userId`, for the identity erasure.
     *
     * @param string|null $organizationId the one organization whose administrators were owed them, instead of every one
     *
     * @return int the number of rows deleted
     */
    public function deleteAllForUser(string $userId, ?string $organizationId = null): int;
}

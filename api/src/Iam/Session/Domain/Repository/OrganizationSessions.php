<?php

declare(strict_types=1);

namespace Erpify\Iam\Session\Domain\Repository;

use Erpify\Iam\Session\Domain\Exception\SessionStoreUnavailable;
use UnexpectedValueException;

/**
 * The sessions of a person told apart by the organization each is of. {@see SessionRepository} answers for the person
 * as a whole.
 */
interface OrganizationSessions
{
    /**
     * Revokes every active session the user holds in the organization and says how many it flipped. The rows are taken
     * in ascending id order before the first is written, which is the order whoever revokes all of them takes them in.
     * MUST run inside a transaction that holds the person, so no sign-in adds one meanwhile.
     *
     * @throws SessionStoreUnavailable  when the store is unreachable
     * @throws UnexpectedValueException when the store yields no affected-row count
     */
    public function revokeActiveIn(string $organizationId, string $userId): int;

    /**
     * The organizations of the user's sessions, the one opened last first. A session that ended counts as long as its
     * row is kept. One whose organization was a guess they never confirmed does not.
     *
     * @throws SessionStoreUnavailable when the store is unreachable
     *
     * @return list<string>
     */
    public function lastOpenedBy(string $userId): array;
}

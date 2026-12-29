<?php

declare(strict_types=1);

namespace Erpify\Iam\Session\Domain\Repository;

use DateTimeImmutable;
use UnexpectedValueException;

/**
 * The sessions of every organization that no longer answer any question, for the sweep that removes them.
 *
 * Apart from {@see SessionRepository} because it acts for nobody: every other statement on the registry is about one
 * session or one person, and is held to the organization the rows belong to.
 */
interface RetiredSessions
{
    /**
     * Hard-deletes the rows that have outlived the registry's retention floor: sessions revoked before
     * `$revokedBefore`, and sessions whose `expiresAt` fell before `$expiredBefore`.
     *
     * Two thresholds rather than one, because the two kinds of dead row are dated by different columns and
     * their windows answer different questions: a revoked row is dead from the instant it was revoked, while
     * an unrevoked one is only dead once its absolute expiry is far enough behind it. **A row goes when the
     * FIRST of its applicable windows elapses**, which is why only the revocation branch names a status:
     * revocation is a decision, so it applies to rows carrying that state, while expiry is a property of the
     * row's own clock and applies to every row. The alternative — judging a revoked row by `revokedAt` alone —
     * lets a revocation lengthen the life of a row that lapsed months earlier, since the bulk revocations
     * stamp `revokedAt = now` on rows already past their expiry.
     *
     * This is the routine retention floor and NOT the erasure path: a GDPR erasure calls
     * {@see SessionRepository::deleteAllForUser()}, immediately and inside its own transaction. Idempotent — a second
     * pass at the same instant finds nothing left and returns 0.
     *
     * @throws \Erpify\Iam\Session\Domain\Exception\SessionStoreUnavailable when the store is unreachable
     * @throws UnexpectedValueException                                     when the store yields no affected-row count
     *
     * @return int the number of rows removed
     */
    public function deleteRetired(DateTimeImmutable $revokedBefore, DateTimeImmutable $expiredBefore): int;
}

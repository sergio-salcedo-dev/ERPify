<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Domain\Repository;

use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Organization\Membership\Domain\Exception\MembershipCardinalityViolated;
use Erpify\Organization\Membership\Domain\MembershipStanding;
use UnexpectedValueException;

/**
 * Aggregate-lifecycle port for {@see Membership}.
 *
 * {@see MembershipRepository::findByUserId()} enforces the one-membership-per-user invariant on both sides:
 * at write time a caller rejects a second grant for a user that already belongs, and at read time it refuses
 * a user the store resolves to more than one membership ({@see MembershipCardinalityViolated}) rather than
 * picking one. {@see administratorsOf()} lists who administers an organization.
 * It does not say whether the account behind the id may still sign in, which only the identity knows.
 *
 * {@see findByUserId()} reads a membership by its person before anybody knows the organization, because it is what
 * answers that. What writes or deletes one does it for the organization the membership is of.
 */
interface MembershipRepository
{
    public function save(Membership $membership): void;

    public function remove(Membership $membership): void;

    /**
     * Hard-deletes the user's membership and returns how many rows went. A membership is a pure link — the
     * user it binds and the organization it binds them to — so once the person is gone, or never joined, there is
     * nothing left in the row that means anything, and no state worth keeping.
     *
     * `user_id` is UNIQUE, so this removes at most one row; it is phrased as a count rather than a boolean
     * because the erasure that consumes it reports counts, and because the uniqueness is a schema fact this
     * port should not have to promise. Idempotent — a second pass over a user with no membership deletes
     * nothing and returns 0.
     *
     * @throws UnexpectedValueException when the store yields no affected-row count
     */
    public function deleteAllForUser(string $userId): int;

    /**
     * The user's membership, or `null` when the user has none.
     *
     * More than one is a broken invariant rather than an answer, and an implementation raises instead of
     * choosing: every reader of this method takes the row it returns as THE user's organization, so returning
     * an arbitrary one would scope the user to a tenant nobody decided on.
     *
     * @throws MembershipCardinalityViolated when the user resolves to more than one membership
     */
    public function findByUserId(string $userId): ?Membership;

    /**
     * Whether the user belongs to the organization, whatever other one they belong to. It answers about the one asked
     * for alone, so it is the question for a user id somebody sent, where {@see findByUserId()} is for a person the
     * caller already knows by a row of its own.
     */
    public function includes(string $organizationId, string $userId): bool;

    /**
     * The person's membership of that organization with its row held until the transaction ends, read again from the
     * store whatever this unit of work already knew of it.
     */
    public function findInForUpdate(string $organizationId, string $userId): ?Membership;

    /**
     * What the person is in each organization they are a member of, as committed now, keyed by the organization's id in
     * lower case and in id order. It answers from the columns and never from an entity already loaded, so a caller that
     * took a lock first reads what the lock protects.
     *
     * The person has to be one the caller has proven, by a session or a credential: the rows are read by their id, and
     * may be read before any organization is in context.
     *
     * @return array<string, MembershipStanding>
     */
    public function standingsOf(string $userId): array;

    /**
     * Who may work in the organization and holds `ADMIN` in it, by id and in id order.
     *
     * @return list<string>
     */
    public function administratorsOf(string $organizationId): array;
}

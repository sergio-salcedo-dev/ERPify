<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Domain\Repository;

use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Organization\Membership\Domain\Exception\UserAlreadyMember;
use Erpify\Organization\Membership\Domain\MembershipStanding;
use UnexpectedValueException;

/**
 * Aggregate-lifecycle port for {@see Membership}.
 *
 * A person may be a member of several organizations, so nothing here answers "the membership" of one: a read names the
 * organization, or answers for each. {@see administratorsOf()} lists who administers an organization.
 * It does not say whether the account behind the id may still sign in, which only the identity knows.
 *
 * What writes or deletes a membership does it for the organization the membership is of.
 */
interface MembershipRepository
{
    /**
     * @throws UserAlreadyMember when the person already has a membership of that organization
     */
    public function save(Membership $membership): void;

    public function remove(Membership $membership): void;

    /**
     * Hard-deletes every membership of the user and returns how many rows went. A membership is a pure link — the
     * user it binds and the organization it binds them to — so once the person is gone, or never joined, there is
     * nothing left in the row that means anything, and no state worth keeping.
     *
     * Idempotent: a second pass over a user with no membership deletes nothing and returns 0.
     *
     * @param string|null $organizationId the one organization the person leaves, instead of every one
     *
     * @throws UnexpectedValueException when the store yields no affected-row count
     */
    public function deleteAllForUser(string $userId, ?string $organizationId = null): int;

    /**
     * Whether the user belongs to the organization, whatever other one they belong to. It answers about the one asked
     * for alone, so it is the question for a user id somebody sent.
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

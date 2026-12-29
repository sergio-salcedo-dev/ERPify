<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Domain\Repository;

use Erpify\Iam\Invitation\Domain\Entity\Invitation;
use UnexpectedValueException;

/**
 * Aggregate-lifecycle port for {@see Invitation}.
 *
 * The accept flow localises the invitation by its id — the emailed token is a `<invitationId>.<secret>`
 * selector-verifier, so the id selects the row and the aggregate's {@see Invitation::verify()} checks the
 * secret. That keeps the token digest opaque (the value object never exposes a lookup-by-hash) and needs no
 * secondary index on the hash.
 *
 * An invitation belongs to the organization that sent it. Whoever acts for one names it and reaches no other's. Two
 * methods take none: the link of a mail is opened before anybody is in context, so {@see organizationOf()} says whose
 * it is and nothing else, and {@see deleteAllForInvitedUser()} is about a person, whom several may have invited.
 */
interface InvitationRepository
{
    public function save(Invitation $invitation): void;

    /**
     * The invitation as the database holds it NOW, not as this process last saw it. Any other read may hand back
     * an entity the unit of work already manages, which reflects what THIS process wrote and nothing a concurrent
     * one committed since; a caller deciding whether a token is still the live one has to read past that. Reloads
     * the managed state, so it must not be used while the caller holds unsaved changes to the same invitation.
     */
    public function findByIdFresh(string $id): ?Invitation;

    /**
     * Loads the invitation under a pessimistic write lock, so two concurrent accepts of the same single-use
     * token serialise on the row: the second caller blocks until the first commits, then re-reads the retired
     * (`ACCEPTED`) status and is rejected. A plain read cannot enforce single-use across two connections — the
     * status IS the gate, and it must be checked and flipped under a held lock. Must run inside a transaction.
     */
    public function findByIdForUpdate(string $organizationId, string $id): ?Invitation;

    /**
     * Which organization sent the invitation, or `null` when there is none with that id.
     */
    public function organizationOf(string $id): ?string;

    /**
     * Whether the organization ever invited the person, whatever became of the invitation.
     */
    public function hasInvited(string $organizationId, string $userId): bool;

    /**
     * Every still-revocable invitation of the organization addressed to the user, under a pessimistic write lock.
     * `SENT` is the only revocable state — `CREATED` has not been delivered and the three terminal states are spent —
     * so the predicate is the filter, not a caller-side check.
     *
     * The lock is what makes revoking several rows survivable under a concurrent accept. Without it the
     * invitee retiring one of them mid-flight would make the aggregate refuse its `SENT → REVOKED` transition
     * and roll the whole operation back, so an incident responder pulling live tokens would revoke NOTHING.
     * `FOR UPDATE` under READ COMMITTED re-evaluates the predicate after the lock is granted, so a row that
     * became `ACCEPTED` simply leaves the set and every other invitation is still revoked. Must run inside a
     * transaction; several rows may come back, because nothing constrains a user to one invitation.
     *
     * @return list<Invitation>
     */
    public function findSentByInvitedUserForUpdate(string $organizationId, string $userId): array;

    /**
     * Hard-deletes every invitation addressed to the user — whichever organization sent it, whatever its status — and
     * returns how many rows went. A terminal `ACCEPTED`, `REVOKED` or `EXPIRED` invitation still carries the invited
     * person's id, so the lifecycle state does not change that the column is personal data and none of them may be
     * spared. The row is deleted rather than scrubbed: it also holds a single-use credential digest, and there is no
     * meaning left in a delivery record for somebody who no longer exists.
     *
     * Unlike its sibling on the membership port this can remove several rows: nothing constrains a user to
     * one invitation. Idempotent — a second pass over a user with none deletes nothing and returns 0.
     *
     * @param string|null $organizationId the one organization whose invitations go, instead of every one's
     *
     * @throws UnexpectedValueException when the store yields no affected-row count
     */
    public function deleteAllForInvitedUser(string $userId, ?string $organizationId = null): int;

    /**
     * Holds every invitation addressed to the person, whichever organization sent it, in one order and until the
     * transaction ends. For an act that takes the person's identity row and may then have to delete them all:
     * accepting and revoking take an invitation before that row, so it has to hold them first.
     */
    public function lockAllForInvitedUser(string $userId): void;
}

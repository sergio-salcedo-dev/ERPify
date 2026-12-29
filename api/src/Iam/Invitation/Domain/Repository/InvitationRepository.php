<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Domain\Repository;

use Erpify\Iam\Invitation\Domain\Entity\Invitation;
use SensitiveParameter;
use UnexpectedValueException;

/**
 * Aggregate-lifecycle port for {@see Invitation}.
 *
 * The accept flow localises the invitation by its id — the emailed token is a `<invitationId>.<secret>`
 * selector-verifier, so the id selects the row and the aggregate's {@see Invitation::verify()} checks the
 * secret. That keeps the token digest opaque (the value object never exposes a lookup-by-hash) and needs no
 * secondary index on the hash.
 *
 * An invitation belongs to the organization that sent it. Whoever acts for one names it and reaches no other's. What
 * takes none is about somebody before it is about an organization: the link of a mail is opened before anybody is in
 * context, so {@see findByIdFresh()} answers to whoever holds its id, and the deletions of a person, or of the holder
 * of an address, go over every organization that invited them.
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
     * The pending invitation of the organization that its register shows by this id, under a pessimistic write lock.
     * The lock is what a concurrent accept waits for, or is waited for by: under READ COMMITTED the predicate is
     * evaluated again once it is granted, so an invitation accepted meanwhile is not found. Must run inside a
     * transaction.
     */
    public function findSentByInvitedUserForUpdate(string $organizationId, string $userId): ?Invitation;

    /**
     * The address of the pending invitation the organization's register shows by this id, or `null` when it shows none.
     */
    public function pendingAddressShownBy(string $organizationId, string $userId): ?string;

    /**
     * The same whichever organization sent it, for whoever acts in all of them.
     */
    public function pendingAddressShownAnywhereBy(string $userId): ?string;

    /**
     * Hard-deletes every invitation with that id of a person — whichever organization sent it, whatever its status —
     * and returns how many rows went: the ones they accepted, or the pending one a register shows by the id. The row is
     * deleted rather than scrubbed: it also holds a single-use credential digest, and there is no meaning left in a
     * delivery record for somebody who no longer exists.
     *
     * Several rows may go, one for each organization the person joined. Idempotent — a second pass over a user with
     * none deletes nothing and returns 0.
     *
     * @param string|null $organizationId the one organization whose invitations go, instead of every one's
     *
     * @throws UnexpectedValueException when the store yields no affected-row count
     */
    public function deleteAllForInvitedUser(string $userId, ?string $organizationId = null): int;

    /**
     * Hard-deletes the invitation the organization has pending for the address, and returns how many rows went.
     *
     * @throws UnexpectedValueException when the store yields no affected-row count
     */
    public function deletePendingTo(string $organizationId, #[SensitiveParameter] string $address): int;

    /**
     * The same in every organization, one after the other by id, so two callers take them in the same order.
     *
     * @throws UnexpectedValueException when the store yields no affected-row count
     */
    public function deleteEveryPendingTo(#[SensitiveParameter] string $address): int;
}

<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Domain\Repository;

use DateTimeImmutable;
use Erpify\Documents\Document\Domain\Entity\UploadIntent;

/**
 * Port for the upload-intent record ({@see UploadIntent}). Every method that writes or locks assumes the
 * caller owns the transaction; none opens one.
 *
 * Time is the database's: {@see now()} is what every judgement of a TTL, a lease or a deadline compares
 * against, read inside the transaction that holds the row.
 */
interface UploadIntentRepository
{
    /**
     * The database clock (`NOW()`): the transaction's start time inside a transaction.
     */
    public function now(): DateTimeImmutable;

    /**
     * Inserts the intent unless another one of its organization already holds its key hash, and says whether it did.
     * An intent with no key hash always inserts. Never raises a unique violation for the key: a violation would close
     * the entity manager, so the conflict is resolved by the statement itself and the winner is read separately.
     */
    public function insertUnlessKeyTaken(UploadIntent $intent): bool;

    public function findByKeyHash(string $organizationId, string $keyHash): ?UploadIntent;

    /**
     * Loads the intent under `SELECT … FOR UPDATE`, re-hydrated from the locked row; null when there is none.
     */
    public function lockForUpdate(string $organizationId, string $id): ?UploadIntent;

    /** Writes the changes made to an intent loaded through {@see lockForUpdate()}. */
    public function save(UploadIntent $intent): void;

    public function delete(UploadIntent $intent): void;

    /**
     * Serialises the claims of one actor, then all claims, for the rest of the transaction: transaction-scoped
     * advisory locks, per actor first, taken after the intent row and with nothing else acquired while held.
     */
    public function lockClaimSlots(string $actorId): void;

    /** Serialises the declares of one actor for the rest of the transaction, so its live-intent cap holds. */
    public function lockDeclareSlot(string $actorId): void;

    /** `Streaming` intents whose lease and deadline are both live, for one actor in one organization. */
    public function countLiveStreamingFor(string $organizationId, string $actorId, DateTimeImmutable $now): int;

    /** `Streaming` intents whose lease and deadline are both live, across every actor and every organization: the installation has one disk. */
    public function countLiveStreaming(DateTimeImmutable $now): int;

    /** `Declared` intents whose TTL has not passed, for one actor in one organization. */
    public function countLiveDeclaredFor(string $organizationId, string $actorId, DateTimeImmutable $now): int;

    /**
     * Deletes those of the given intents that are the organization's and still `Committed` before `$cutoff`, and
     * returns how many it deleted.
     *
     * @param non-empty-list<string> $ids
     */
    public function deleteCommittedAmong(string $organizationId, array $ids, DateTimeImmutable $cutoff): int;

    /**
     * Locks every intent of the scope (at most one: the scope id is unique) until the transaction ends, loading
     * nothing. The first lock of the erasure, because it is the first lock the commit and the reaper take: sharing it
     * serialises every path that could meet the scope's keystore row. Takes no row when the intent is gone (its
     * retention sweep ran), which is the case where no upload can be in flight either.
     */
    public function lockByScope(string $organizationId, string $scopeId): void;

    /**
     * Rewrites every intent of the subject, in every organization: the actor to the erased-person marker and the key
     * hash to NULL in every state, and the `Declared` and `Streaming` ones to `Expired` with their lease set to now.
     * Deletes nothing, so the reaper still tombstones a scope that was minted. One statement for each organization,
     * over the subject's rows in ascending id, each locked first, in the caller's transaction; returns how many rows
     * it rewrote.
     */
    public function anonymiseActor(string $subjectId): int;
}

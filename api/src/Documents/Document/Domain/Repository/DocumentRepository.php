<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Domain\Repository;

use Erpify\Documents\Document\Domain\Entity\Document;
use Erpify\Documents\Document\Domain\Entity\DocumentCustody;
use Erpify\Documents\Document\Domain\Exception\DocumentNotFound;
use Erpify\Shared\Persistence\Domain\Exception\ConcurrentUniqueWrite;

/**
 * Aggregate-lifecycle port for {@see Document}.
 *
 * Every read and lock names the organization, and a document of another one is absent: `null`, or the same
 * {@see DocumentNotFound} as an id nobody holds. What has to look across organizations is a sweep's
 * ({@see \Erpify\Documents\Document\Domain\Erasure\DocumentErasureBacklog} and its siblings).
 *
 * Every method that writes assumes the caller owns the transaction; none opens one.
 */
interface DocumentRepository
{
    /**
     * Inserts a new document with its first custody row, so both exist or neither does. A first version also inserts
     * the row of its new series first, the row the series' later takes lock.
     *
     * @throws ConcurrentUniqueWrite when another document of the organization already holds the idempotency
     *                               key hash
     */
    public function add(Document $document, DocumentCustody $firstCustody): void;

    /**
     * Loads the document under `SELECT … FOR UPDATE`. The compare-and-set that follows never runs against a
     * stale snapshot, and a custody sequence number computed after this returns cannot be computed
     * concurrently for the same document.
     *
     * @throws DocumentNotFound when the organization holds no document with this id
     */
    public function lockForUpdate(string $organizationId, string $id): Document;

    /**
     * Rewrites the uploader of every document uploaded by the subject, in every organization, to
     * {@see \Erpify\Documents\Document\Domain\ErasedPersonMarker::UUID} and nulls its idempotency key hash,
     * whatever state it is in — `Erased` included, because this is reference anonymisation and not a state
     * change — and returns how many rows were rewritten.
     *
     * One statement for each organization, over the subject's rows in ascending id, each locked first. It loads no
     * `Document` into the unit of work: a managed instance read before this runs would keep the subject's id in the
     * identity map, which is why the erasure path never reads through the ORM.
     *
     * Idempotent: a second pass finds no row naming the subject.
     *
     * @param string|null $organizationId the one organization whose rows are rewritten, instead of every one's
     */
    public function anonymiseUploader(string $subjectId, ?string $organizationId = null): int;

    public function findById(string $organizationId, string $id): ?Document;

    /**
     * The document of the organization holding the actor-scoped idempotency key hash, in whatever state, read without
     * a lock: the declare step's re-read after it inserted its intent.
     */
    public function findByIdempotencyKeyHash(string $organizationId, string $keyHash): ?Document;

    public function existsForScope(string $organizationId, string $scopeId): bool;

    /**
     * Sets `promoted_at` to the database clock by compare-and-set — only on a `Received` row whose
     * `promoted_at` is still NULL — and says whether this call set it. The caller that set it is the one
     * that publishes the scan wake-up, in the same transaction as this call.
     */
    public function markPromoted(string $organizationId, string $id): bool;
}

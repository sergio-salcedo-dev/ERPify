<?php

declare(strict_types=1);

namespace Erpify\Shared\Privacy\Application;

/**
 * The seam through which an identity erasure reaches a module that holds a person's id, without importing it.
 * `Iam/Identity` orchestrates the erasure; a module that persists a person's id owns the removal of its own
 * copy and exposes it here, so the orchestrator learns that "a module erases references to a person" and
 * nothing about what a document, a custody row or a preferences row is.
 *
 * Both consumers of the identity purge — the erasure itself and its re-sweep — call it inside their one
 * transaction, which is why an implementation joins that transaction instead of opening its own and why a
 * failure inside it aborts the whole erasure: nothing is half-erased, and a re-run is safe.
 *
 * **The implementation owns its lock order, and the caller owns where in the chain it runs.** The lock order
 * across modules is fixed by the caller (identity, sessions, audit and event-store rows are already held when
 * this runs), so an implementation may take row locks of its own tables and no others.
 *
 * It rewrites or removes; it never judges whether the subject is a live person, which is knowledge of the
 * module that owns people. Idempotent: a second pass over the same subject finds nothing naming them.
 *
 * The implementations are collected by tag, in the way {@see PersonReferenceSource} is, and both consumers
 * are handed {@see ChainedPersonReferenceErasure}, which runs them all.
 */
interface PersonReferenceErasure
{
    /**
     * With an organization, only its own rows are touched: the person leaves it and stays a person, so a holder whose
     * rows belong to nobody but the person answers zero and removes nothing.
     *
     * @return ErasedPersonReferences what was rewritten or removed, under the word this holder names itself by
     */
    public function eraseReferencesTo(string $subjectId, ?string $organizationId = null): ErasedPersonReferences;
}

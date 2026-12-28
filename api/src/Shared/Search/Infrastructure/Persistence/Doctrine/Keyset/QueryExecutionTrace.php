<?php

declare(strict_types=1);

namespace Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\Keyset;

/**
 * The single point of semantic truth for a keyset query's identity.
 *
 * Composes the immutable receipts of everything that shapes the result set
 * ordering and selection — organization, entity, filters, sort, limit — into
 * one sealed value object: constructed once, never mutated. Its canonical
 * representation (built by {@see FingerprintCanonicalizer}) is hashed into the
 * cursor's fingerprint, so a drift in how this trace is BUILT is the only
 * remaining mode of silent cursor corruption — which is exactly why
 * `TraceEquivalenceStabilityTest` pins its byte-for-byte stability.
 *
 * AR24 (trace governance): the trace must capture the full order-decision
 * space. Adding a dimension (soft-delete scoping) is a deliberate, central change
 * here — a new constructor argument, a new canonical segment and a bump of the
 * cursor contract version `v`, since it alters every fingerprint — never an
 * incidental patch scattered across collaborators.
 */
final readonly class QueryExecutionTrace
{
    public function __construct(
        /**
         * The organization the page was read for. The first member of the canonical chain, so a cursor minted
         * under one organization fails its fingerprint under every other.
         */
        public string $organizationId,
        public string $entity,
        public AppliedFilters $filters,
        public AppliedSort $sort,
        public AppliedLimit $limit,
        /**
         * The repository-authored base query's structural identity (its `SELECT`/
         * `FROM`/`JOIN`/base `WHERE`), captured before any request filter is applied.
         *
         * why: the root entity FQCN alone does not distinguish two routes that share
         * an aggregate root but scope it differently — the account collection
         * (`FROM BankAccount ba JOIN Bank b`) and a bank's nested accounts
         * (`FROM BankAccount ba WHERE ba.bankId = :bankId`) mint the same order
         * decision. Without this segment their fingerprints collide, so a cursor
         * minted on one is accepted on the other and paginates across a foreign
         * scope — a privilege-scope-widening bypass once the two routes gain
         * divergent access. Binding the base query into the fingerprint makes a
         * cross-scope cursor fail fingerprint validation (`422 invalid-cursor`).
         * Structural, not value-bound: `:bankId = A` and `:bankId = B` share the
         * base identity — the parameter value is the filter's job, not the scope's.
         */
        public string $baseQuery,
    ) {
    }
}

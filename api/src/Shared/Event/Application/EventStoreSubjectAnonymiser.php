<?php

declare(strict_types=1);

namespace Erpify\Shared\Event\Application;

/**
 * GDPR erasure over the reproducible business log — the sanctioned mutation `event_store` admits, and today
 * the only one. `docs/adr/event-store-and-projections.md` D12 is the decision: the log stops being strictly
 * immutable and becomes append-only with a closed set of first-class mutations, which is the shape
 * `docs/adr/audit-activity-log.md` already adopted for the sibling log of PII.
 *
 * It exists because `PersistDomainEventMiddleware` appends **every** dispatched event before Messenger picks a
 * transport — routed, unrouted, sync alike — so for an event whose aggregate IS a person the `aggregate_id`
 * **is** that person's real identifier, and nothing in the erasure chain reached this table. The subject's id
 * outlived their own erasure, permanently.
 *
 * **It erases by VALUE, never by enumerating events or keys**, and that is the load-bearing part. The
 * inventory of "which events carry a person's id" has been wrong twice — it missed `SessionRevoked`, then
 * `AllSessionsRevoked` and `OtherSessionsRevoked` — and a list that has failed twice is not a foundation for
 * an erasure. A predicate on the value reaches every event that contains it, present and future, with no
 * producer having to remember anything. The preventive alternative — that the id never be written — depends
 * on the memory of whoever adds the next event and would need a gate of its own: more machinery for a weaker
 * guarantee.
 *
 * **One pseudonym for every row of one subject, and the reason is NOT the stream UNIQUE.** That constraint
 * spans `(tenant_id, aggregate_id, aggregate_version)`, `tenant_id` is `NULL` on the events of a person
 * (only an `OrganizationDomainEvent` carries one), and Postgres compares nulls as distinct — so on the rows
 * this rewrites it imposes nothing, measured against `pg_indexes` rather than the migration;
 * `aggregate_version` is informative by decision (the D4 amendment in
 * `docs/adr/event-store-and-projections.md`). The reasons that do hold are two, and both are per pass:
 * within one pass a person must not split into several anonymous identities, which is why the pseudonym is
 * the one the actor pass of the same erasure or re-sweep tick minted for the audit axes; and the events one
 * pass rewrites share one version sequence under a single `aggregate_id` — the identity events and the two
 * bulk session revokes alike — so moving them apart would scatter a coherent stream even while no constraint
 * complained. Across passes the pseudonyms differ by design: carrying one forward would need it stored beside
 * the real id, the mapping D4 vetoes.
 *
 * Idempotent by construction: a second pass matches nothing, because the value it searched for is gone. That
 * is not the same as saying nothing can reintroduce it — a transaction that loaded the subject before this
 * ran can still append afterwards, and no single statement can reach a row that does not exist yet. The
 * idempotence is what lets the erasing context repeat the pass for a window after the erasure instead
 * (`docs/adr/audit-activity-log.md` D4.2).
 *
 * **It never learns which identifiers denote people, and the caller must.** Matching by value is what makes
 * it reach every event, and equally what makes it reach every aggregate: handed an identifier that denotes a
 * bank, it rewrites that bank's stream just as willingly. That is deliberate — the shared module has no
 * business classifying persons, the same assignment `docs/adr/audit-activity-log.md` D4 makes for the audit
 * trail's resource axis — so establishing that the argument denotes a person is a precondition owned by the
 * context that owns people, and the erasure that calls this satisfies it before calling.
 */
interface EventStoreSubjectAnonymiser
{
    /**
     * Irreversibly rewrites every occurrence of the pair's `subjectId` in the log to its `pseudonym` — a UUID
     * minted fresh in the erasure, with no original value, no mapping table and no deterministic derivation
     * (D4 of `docs/adr/audit-activity-log.md` vetoes the last two by name). The pair arrives as one value
     * because the two members are indistinguishable by shape, and a swapped pair rewrites nothing while
     * reporting success.
     *
     * @param string|null $organizationId the one organization whose events are rewritten, or `null` for every
     *                                    organization's and those of none
     *
     * @return int rows the erasure rewrote
     */
    public function anonymise(SubjectPseudonymisation $pseudonymisation, ?string $organizationId = null): int;
}

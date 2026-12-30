<?php

declare(strict_types=1);

namespace Erpify\Shared\Audit\Application;

use Erpify\Shared\Audit\Domain\AuditResource;

/**
 * GDPR erasure over the *resource* axis of the append-only trail — the third sanctioned mutation on
 * `audit_log`, beside the retention pruner's DELETE and {@see AuditActorAnonymiser}'s actor rewrite.
 *
 * It exists because those two axes answer different questions and can name the same person. The actor
 * anonymiser forgets *who acted*; this forgets *who was acted upon*. Leaving the second unforgotten is not
 * cosmetic: when a subject both acts and is the resource of the same row — a role change a subject once made
 * to their own identity is such a row — erasing only the actor leaves the fresh pseudonym beside the real id
 * in one row, a reversible crosswalk that re-attributes every other anonymised row of that person through the
 * indexed `resourceId` filter.
 *
 * **This module never decides which resource types denote a natural person.** The caller passes the type,
 * because that knowledge belongs to the bounded context that owns the person — the assignment
 * `docs/adr/audit-activity-log.md` D4 makes, and which this port implements rather than reverses. Keeping it
 * a separate port from {@see AuditActorAnonymiser} is the same decision at the interface level: the two
 * erasures are distinct legal operations and are never merged (`docs/adr/regulatory-audit-trail.md` D15),
 * so the actor interface never grows a resource verb and its CLI stays provably single-statement.
 */
interface AuditResourceAnonymiser
{
    /**
     * Irreversibly rewrites `$resource`'s id to `$pseudonym` across every row naming it, and raises the
     * materialised `resource_erased` flag. Idempotent — a second pass with the original id matches nothing.
     *
     * **It also redacts request metadata, and a caller reading only this contract has to know it.** On the
     * rows it matches whose `actor_type` is `anonymous`, `ip` and `user_agent` are overwritten with
     * {@see \Erpify\Shared\Audit\Domain\AuditRedaction::SENTINEL}: nobody was authenticated to write such a
     * row, so it records no discriminant for whose address it holds and that address may be the subject's
     * own. Rows with an identified actor keep both columns untouched. This is therefore the second writer of
     * that sentinel — `ip = '[REDACTED]'` does not imply `actor_erased` — and not a second redaction policy;
     * `docs/adr/audit-activity-log.md` D4 states the cost it accepts.
     *
     * **It clears `correlation_id` on every row it matches, whoever acted.** The logs keep that id beside the path of
     * the request that wrote the row, and that path can hold the very id this pass rewrites.
     *
     * The pseudonym is an **input**, not minted here: the caller has already anonymised the same subject's
     * actor rows and passes that pseudonym, so both axes of one person collapse onto one anonymous identity
     * and the subject's rows stay linked to each other after the erasure. Minting a second
     * pseudonym would split one person into two anonymous actors for no gain.
     *
     * @param string|null $organizationId the one organization whose rows are rewritten, or `null` for every
     *                                    organization's and those of none
     *
     * @return int rows whose `resource_id` was rewritten
     */
    public function anonymise(AuditResource $resource, string $pseudonym, ?string $organizationId = null): int;
}

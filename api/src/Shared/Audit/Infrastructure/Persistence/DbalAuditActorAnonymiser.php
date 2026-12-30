<?php

declare(strict_types=1);

namespace Erpify\Shared\Audit\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Erpify\Shared\Audit\Application\ActorAnonymisationResult;
use Erpify\Shared\Audit\Application\ActorTrail;
use Erpify\Shared\Audit\Application\AuditActorAnonymiser;
use Erpify\Shared\Audit\Domain\AuditRedaction;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecurityOrganization;
use Erpify\Shared\Uuid\Domain\Uuid;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * {@link AuditActorAnonymiser} over the append-only `audit_log` via plain DBAL. The "forget me" erasure is
 * one parameterised UPDATE that overwrites a subject's `actor_id` with a single freshly minted UUIDv7,
 * redacts `ip`/`user_agent` to {@see AuditRedaction::SENTINEL}, clears `correlation_id` and raises the
 * materialised `actor_erased` flag — never a DELETE, so the security trail survives. The correlation id goes
 * because it is also in the logs of the request that wrote the row, which no erasure rewrites and which may name
 * the person. The sentinel is written unguarded, over a never captured value as readily as over a real one, which
 * is sound HERE and only here: every row it matches was authored by the one person being forgotten, so nothing it
 * overwrites belonged to anybody else.
 * The original
 * id is neither stored nor derivable from the pseudonym, so the link to the person is broken irreversibly
 * (effective anonymisation, not keyed pseudonymisation that a leaked key could reverse). The narrowing
 * `WHERE actor_id = …` makes it idempotent: a re-run with the original id matches nothing.
 *
 * One UPDATE, no batching or advisory lock: a single subject's rows are bounded by that actor's own
 * activity, unlike the retention pruner that sweeps the whole table. `metadata` is deliberately left
 * untouched, on the ADR invariant that it carries no PII (only ids and discriminants) — revisit this
 * (grow a metadata redactor) the day an action stores personal data there.
 *
 * **The rows are taken in `id` order, and that clause is not decoration.** This statement has a caller that holds
 * no prior lock: the `audit:gdpr:erase` CLI, which erases the actor axis on its own through {@see
 * \Erpify\Shared\Audit\Application\EraseActorAuditTrail} — in a transaction of its own that holds nothing else
 * when this statement starts. Concurrent with an identity erasure, the two overlap on every row where the CLI's
 * actor is also the erasure subject's resource, and a bare `WHERE` takes those in whatever order the planner
 * chose — the opposite one is a deadlock. Ordering each transaction's own acquisitions is enough HERE because
 * this is a single statement; it is not enough for the erasure, whose two passes span two statements and
 * therefore need {@see \Erpify\Shared\Audit\Application\AuditSubjectRowLock} over their union. Under that lock
 * this clause is redundant and free.
 *
 * **Told no organization, it reaches the actor's rows whichever one they belong to**, and those of none, through
 * {@see RowSecurityOrganization::reachingRowsNaming()}: the policy of the table would otherwise show the caller its own
 * organization's and the erasure would report success over the rest. The pseudonym is named with the person because the
 * rewritten rows have to stay within reach. Told one, the statement names it as well: a person who leaves an
 * organization stays a person, and the rows of the others are not that one's to rewrite.
 *
 * Both operations guard the id with {@see Uuid::ensure()} at this edge: the only caller (the CLI) already
 * validates, so this is defence in depth — a future caller that skips that check fails on a malformed id
 * with a domain error here rather than a raw driver exception from the `CAST(… AS UUID)`.
 */
#[AsAlias(AuditActorAnonymiser::class)]
final readonly class DbalAuditActorAnonymiser implements AuditActorAnonymiser
{
    public function __construct(
        private Connection $connection,
        private RowSecurityOrganization $rowSecurity,
    ) {
    }

    #[Override]
    public function trailOf(string $actorId): ActorTrail
    {
        Uuid::ensure($actorId);

        $counted = $this->rowSecurity->reachingRowsNaming(
            [$actorId],
            fn (): array|false => $this->connection->fetchAssociative(
                'SELECT COUNT(*) AS rows, COUNT(DISTINCT organization_id) AS organizations FROM audit_log '
                . 'WHERE actor_id = CAST(:actor_id AS UUID)',
                ['actor_id' => $actorId],
            ),
        );
        $rows = $counted['rows'] ?? null;
        $organizations = $counted['organizations'] ?? null;

        return new ActorTrail(
            \is_numeric($rows) ? (int) $rows : 0,
            \is_numeric($organizations) ? (int) $organizations : 0,
        );
    }

    #[Override]
    public function anonymise(
        string $actorId,
        ?string $organizationId = null,
        ?string $pseudonym = null,
    ): ActorAnonymisationResult {
        Uuid::ensure($actorId);

        $pseudonym ??= Uuid::generate();
        Uuid::ensure($pseudonym);

        $affectedRows = $this->rowSecurity->reachingRowsNaming(
            [$actorId, $pseudonym],
            fn (): int => (int) $this->connection->executeStatement(
                'UPDATE audit_log '
                . 'SET actor_id = CAST(:pseudonym AS UUID), ip = :redacted, user_agent = :redacted, '
                . 'actor_erased = TRUE, correlation_id = NULL '
                . 'WHERE id IN ('
                . 'SELECT id FROM audit_log WHERE actor_id = CAST(:actor_id AS UUID)'
                . (null === $organizationId ? '' : ' AND organization_id = CAST(:organization_id AS UUID)')
                . ' ORDER BY id FOR UPDATE'
                . ')',
                [
                    'pseudonym' => $pseudonym,
                    'redacted' => AuditRedaction::SENTINEL,
                    'actor_id' => $actorId,
                    ...(null === $organizationId ? [] : ['organization_id' => $organizationId]),
                ],
            ),
        );

        return new ActorAnonymisationResult($pseudonym, $affectedRows);
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Shared\Event\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Erpify\Shared\Event\Application\EventStoreSubjectAnonymiser;
use Erpify\Shared\Event\Application\SubjectPseudonymisation;
use Erpify\Shared\Event\Infrastructure\Serialization\PrimitivesDomainEventSerializer;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecurityOrganization;
use Erpify\Shared\Uuid\Domain\Uuid;
use InvalidArgumentException;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * The single parameterised `UPDATE` that D12 sanctions, on the Connection the EntityManager wraps so it
 * commits or rolls back with the erasure that called it.
 *
 * One statement covers every axis, and it has to: an implementation that rewrote only `aggregate_id` would
 * leave `SELECT aggregate_id FROM event_store` green while the identifier stayed alive in the `payload` of
 * the row beside it — a claim whose only evidence is the half it chose to look at.
 *
 * **Why the JSON columns are matched by value, under any key.** The identifier appears under different key names —
 * `userId` in two session events today, `invitedUserId` in every invitation row written before that envelope moved
 * the id to its aggregate column, which are not migrated and are still here. Matching by key name would be a
 * declaration that checks only itself: it would go green on exactly the events nobody remembered to list, and on
 * none of the historical shapes. Matching the value over the serialised column reaches any key, including one
 * nobody has written yet and one nobody remembers having written: the `WHERE` reads the UUIDs extracted from that
 * serialised text, and the `SET` rewrites the text itself.
 *
 * **Case-insensitively, and that is not defensive programming.** `aggregate_id` is a `uuid` column, so
 * Postgres normalises its case on both sides of a comparison; `payload` and `metadata` are jsonb TEXT and it
 * does not, while the HTTP layer hands the identifier down in whatever case the caller spelled it
 * (`Uuid::ensure()` validates without normalising). The sibling axis was measured to leak exactly this way:
 * the same identifier in upper case passed a `LIKE` and failed an `ILIKE`. The `WHERE` gets case folding from
 * comparing `uuid` values; the `SET` gets it from the `'gi'` flags.
 *
 * **Why the `WHERE` reads an array of UUIDs rather than the text.** Matching `col::text ILIKE '%id%'` is a
 * sequential scan of the whole log (measured: ~3 s at 1M rows). `event_store_uuids(col)` collects every
 * UUID-shaped window of the serialised text, de-duplicated: it takes the maximal runs of `[0-9a-fA-F-]`, splits
 * each on `-` and reads every sequence of the last 8 characters of a group, three groups of 4 and the first 12
 * of the next — so overlapping windows are all found, in one linear pass, and with no `'i'` flag whose meaning
 * would depend on a collation. A GIN index over that expression answers `@>` in 9–144 ms at 1M rows.
 * It selects exactly the rows `ILIKE '%id%'` selects, for any key, any depth and any case:
 * `EventStoreSubjectPredicateEquivalenceFunctionalTest` holds the two equal over an adversarial corpus. A
 * trigram index over the text was measured too and lost on size and insert cost — 425 MB against 138 MB,
 * and inserts ×7.8 against roughly ×2–×7 (a noisy range). The expression in the
 * policy must stay the one the migration indexes, character for character, or the planner cannot use the index;
 * `EventStoreSubjectAnonymiserPlanFunctionalTest` asks the planner whether it still does.
 *
 * **The planner reaches those indexes through the table's policy and not through this `WHERE`,** because neither array
 * operator is leakproof and a condition that is not may only be asked of a row the policy already let through. So the
 * policy for `UPDATE` repeats the predicate over the people this statement names in {@see RowSecurityOrganization}, the
 * pseudonym among them, or the row it writes would be refused. With nobody named the statement fails and does not
 * answer zero. The policy reaches every organization's events of those people, so an erasure bounded to one is bounded
 * by the statement alone, which names it.
 *
 * **Both members of the pair are validated UUIDs, and both have to be.** The pattern needs it because a
 * regular expression would otherwise read metacharacters out of it; the replacement needs it because Postgres
 * gives that string its own syntax too, where `\1`…`\9` are back-references and `\&` is the whole match.
 * {@see SubjectPseudonymisation} validates both when it is built, and this adapter validates them again
 * immediately before the statement: the interpolation is safe only while the canonical 36-character form
 * holds, and a class invariant is one that reflection or `unserialize()` can bypass, so the guard sits at the
 * boundary where the value becomes syntax.
 *
 * **A rewritten row loses its `metadata.correlation_id`.** That id is also in the logs of the request that published
 * the event, which no erasure rewrites and some of whose lines name a person; beside the pseudonym this statement
 * writes, it would lead from one to the other. A row this statement does not match keeps it. One whose correlation id
 * IS the person's gets the pseudonym there, which is that of no request: without the key the row would name nobody, and
 * the policy, which takes only a row that names somebody of the erasure, would refuse it and the whole erasure with it.
 * The server mints that id for each request, so such a row is one imported or written by hand.
 *
 * **`metadata` is covered even though it holds no person's id, and that goes one column beyond D12's letter.**
 * The reason is NOT that the ADR reserves it for an actor id: D9 names `correlation_id` (written) and
 * `causation_id` (reserved), which identify an event and a request rather than a person. It is that this
 * anonymiser's guarantee is defined over the ROW, not over a remembered list of columns — covering the third
 * one removes an exception rather than adding a responsibility. The predicate is by value, so while the
 * column holds no person's identifier the statement rewrites nothing; the day it does, nobody has to remember.
 * Named here rather than smuggled, and amended into D12 rather than left as a docblock speaking for an ADR.
 */
#[AsAlias(EventStoreSubjectAnonymiser::class)]
final readonly class DbalEventStoreSubjectAnonymiser implements EventStoreSubjectAnonymiser
{
    public function __construct(
        private Connection $connection,
        private RowSecurityOrganization $rowSecurity,
    ) {
    }

    #[Override]
    public function anonymise(SubjectPseudonymisation $pseudonymisation, ?string $organizationId = null): int
    {
        $subjectId = $pseudonymisation->subjectId;
        $pseudonym = $pseudonymisation->pseudonym;
        Uuid::ensure($subjectId);
        Uuid::ensure($pseudonym);

        if (0 === \strcasecmp($subjectId, $pseudonym)) {
            // A pair that bypassed its factory: rewriting the id to itself would report every row anonymised.
            throw new InvalidArgumentException('A subject cannot be pseudonymised under its own identifier.');
        }

        $rewrite = fn (): int|string => $this->connection->executeStatement(
            'UPDATE event_store SET '
            . 'aggregate_id = CASE WHEN aggregate_id = CAST(:subject_id AS UUID) '
            . 'THEN CAST(:pseudonym AS UUID) ELSE aggregate_id END, '
            . "payload = CAST(regexp_replace(payload::text, :subject_id, :pseudonym, 'gi') AS JSONB), "
            . "metadata = CASE WHEN metadata->>:correlation_key ILIKE '%' || :subject_id || '%' "
            . "THEN CAST(regexp_replace(metadata::text, :subject_id, :pseudonym, 'gi') AS JSONB) "
            . '|| jsonb_build_object(CAST(:correlation_key AS TEXT), CAST(:pseudonym AS UUID)) '
            . "ELSE CAST(regexp_replace(metadata::text, :subject_id, :pseudonym, 'gi') AS JSONB) "
            . '- :correlation_key END '
            . 'WHERE (aggregate_id = CAST(:subject_id AS UUID) '
            . 'OR event_store_uuids(payload) @> ARRAY[CAST(:subject_id AS UUID)] '
            . 'OR event_store_uuids(metadata) @> ARRAY[CAST(:subject_id AS UUID)])'
            . (null === $organizationId ? '' : ' AND tenant_id = CAST(:organization_id AS UUID)'),
            [
                'subject_id' => $subjectId,
                'pseudonym' => $pseudonym,
                'correlation_key' => PrimitivesDomainEventSerializer::CORRELATION_ID,
                ...(null === $organizationId ? [] : ['organization_id' => $organizationId]),
            ],
        );

        return (int) $this->rowSecurity->reachingRowsNaming([$subjectId, $pseudonym], $rewrite);
    }
}

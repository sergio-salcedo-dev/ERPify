<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * Holds the event log to the organization of the connection, with a closed list of the aggregates whose events belong
 * to nobody.
 *
 * Every event of an organization names it already, so no row changes: the three constraints that asked it of three
 * aggregates become one that also refuses an aggregate nobody listed. The key to `organization` is added whole, which
 * reads the table once: 77 ms over a million rows, against 61 in two steps.
 *
 * There is one policy per command, and that is what keeps an erasure on its indexes. PostgreSQL may only use an index
 * for a condition of the statement when its operator is leakproof, and those over `event_store_uuids()` are not, so the
 * erasure finds its rows through the policy's own expression. In one policy for every command that expression is beside
 * the organization, and with one in context the planner walked its 300,000 rows of a million: 15,047 ms against 25.
 *
 * - Reading shows the rows of the organization; those of the names being projected, whoever they belong to; the rows of
 *   nobody of one stream whose id is proven; and those that name a person being erased.
 * - Appending takes a row of the organization, and one of nobody from anybody.
 * - Rewriting is an erasure's and nobody else's: `required_people_to_erase()` raises when there is none, where an
 *   answer of no rows would be a success reported over a row still naming the person.
 *
 * No policy is for `DELETE`, which the role of the application was never granted.
 */
final class Version20261229075429 extends AbstractMigration
{
    private const string OF_NOBODY = "'Iam.Identity', 'Iam.Session', 'Shared.Image'";

    private const array OWNED = [
        'bank' => 'Backoffice.Bank',
        'bank_account' => 'Backoffice.BankAccount',
        'iam_invitation' => 'Iam.Invitation',
    ];

    #[Override]
    public function getDescription(): string
    {
        return 'Hold event_store to the organization of the connection, one policy per command.';
    }

    public function up(Schema $schema): void
    {
        $this->refuseIfAny(
            '(aggregate_type IN (' . self::OF_NOBODY . ')) <> (tenant_id IS NULL)',
            'aggregate_type',
            'name no organization and should, or name one and should not; their aggregates are',
        );
        $this->refuseIfAny(
            'tenant_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM organization o WHERE o.id = tenant_id)',
            'tenant_id',
            'name an organization that does not exist',
        );

        foreach (\array_keys(self::OWNED) as $constraint) {
            $this->addSql(\sprintf('ALTER TABLE event_store DROP CONSTRAINT event_store_%s_has_organization', $constraint));
        }

        $this->addSql('ALTER TABLE event_store ADD CONSTRAINT event_store_organization_presence CHECK ((aggregate_type IN (' . self::OF_NOBODY . ')) = (tenant_id IS NULL))');
        $this->addSql('ALTER TABLE event_store ADD CONSTRAINT fk_event_store_organization FOREIGN KEY (tenant_id) REFERENCES organization (id)');

        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION events_being_projected() RETURNS text[]
            LANGUAGE sql STABLE PARALLEL SAFE
            RETURN CASE
                WHEN pg_input_is_valid(current_setting('app.projected_events', true), 'text[]')
                THEN CAST(current_setting('app.projected_events', true) AS text[])
            END
            SQL);
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION required_people_to_erase() RETURNS uuid[]
            LANGUAGE plpgsql STABLE PARALLEL SAFE
            AS $$
            DECLARE
                people uuid[] := people_being_erased();
            BEGIN
                IF people IS NULL THEN
                    RAISE insufficient_privilege
                        USING MESSAGE = 'the event log is rewritten only for a person being erased';
                END IF;

                RETURN people;
            END
            $$
            SQL);

        $this->addSql('ALTER TABLE event_store ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE event_store FORCE ROW LEVEL SECURITY');
        // Each subquery is evaluated once per statement; the bare call would be once per row. And with nobody being
        // erased no identifier is extracted from the rows a read is refused.
        $this->addSql(
            'CREATE POLICY event_store_read ON event_store FOR SELECT USING ('
            . 'tenant_id = (SELECT current_organization()) '
            . 'OR event_name = ANY (CAST((SELECT events_being_projected()) AS text[])) '
            . 'OR (tenant_id IS NULL AND aggregate_id = (SELECT proven_key())) '
            . 'OR ((SELECT people_being_erased()) IS NOT NULL AND ' . self::naming('people_being_erased') . '))',
        );
        $this->addSql(
            'CREATE POLICY event_store_append ON event_store FOR INSERT WITH CHECK ('
            . 'tenant_id IS NULL OR tenant_id = (SELECT current_organization()))',
        );
        $this->addSql(
            'CREATE POLICY event_store_erasure ON event_store FOR UPDATE USING ('
            . self::naming('required_people_to_erase') . ')',
        );
    }

    #[Override]
    public function down(Schema $schema): void
    {
        $this->addSql('DROP POLICY event_store_erasure ON event_store');
        $this->addSql('DROP POLICY event_store_append ON event_store');
        $this->addSql('DROP POLICY event_store_read ON event_store');
        $this->addSql('ALTER TABLE event_store NO FORCE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE event_store DISABLE ROW LEVEL SECURITY');
        $this->addSql('DROP FUNCTION required_people_to_erase()');
        $this->addSql('DROP FUNCTION events_being_projected()');
        $this->addSql('ALTER TABLE event_store DROP CONSTRAINT fk_event_store_organization');
        $this->addSql('ALTER TABLE event_store DROP CONSTRAINT event_store_organization_presence');

        foreach (self::OWNED as $constraint => $type) {
            $this->addSql(\sprintf("ALTER TABLE event_store ADD CONSTRAINT event_store_%s_has_organization CHECK (aggregate_type <> '%s' OR tenant_id IS NOT NULL)", $constraint, $type));
        }
    }

    /**
     * Stops before anything changes, saying how many events there are, what they have in common and what to do next.
     */
    private function refuseIfAny(string $condition, string $what, string $complaint): void
    {
        $found = $this->connection->fetchNumeric(\sprintf(
            "SELECT COALESCE(SUM(events), 0), string_agg(value || ' (' || events || ')', ', ' ORDER BY value) FROM "
            . '(SELECT CAST(%1$s AS text) AS value, COUNT(*) AS events FROM event_store WHERE %2$s GROUP BY %1$s) found',
            $what,
            $condition,
        )) ?: [0, ''];
        [$count, $values] = \array_map(static fn (mixed $value): string => \is_scalar($value) ? (string) $value : '', $found);

        $this->abortIf('0' !== $count, \sprintf(
            '%s event(s) %s: %s. Nothing was changed. Start the previous image again, and list them as the owner of the '
            . 'database: SELECT sequence, event_name, aggregate_type, aggregate_id, tenant_id FROM event_store WHERE %s '
            . 'ORDER BY sequence; — docs/deployment-guide.md says who decides about them. A test database is made again '
            . 'with `make db.test.reset`.',
            $count,
            $complaint,
            $values,
            $condition,
        ));
    }

    /** The rows that name one of the people a function answers, in the expressions the indexes of the table are over. */
    private static function naming(string $people): string
    {
        return \sprintf(
            '(aggregate_id = ANY (CAST((SELECT %1$s()) AS uuid[])) '
            . 'OR event_store_uuids(payload) && (SELECT %1$s()) '
            . 'OR event_store_uuids(metadata) && (SELECT %1$s()))',
            $people,
        );
    }
}

<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * Gives each row of the audit trail the organization it belongs to, and holds the trail to it.
 *
 * The rows an account wrote, those that describe a change and those about a member take the only organization there is:
 * an installation with one has nobody else's. An anonymous request, a schedule or a console run names none, so its other
 * rows stay without one and are shown to nobody.
 *
 * The rows are filled by adding the column while the connection acts for that organization. Its default is evaluated
 * once, when it is added, and stands for every existing row, so only the ones left without an organization are
 * rewritten. Measured over 1.5 million rows, a tenth of them of nobody: 8 seconds against 55 for an UPDATE of the rest,
 * and 14 to 17 for the whole migration with its foreign key and its indexes. The table is locked for reads and writes
 * until it commits.
 *
 * The default the column keeps is not a guess at an owner: it is the organization the connection acts for, which is
 * what the policy compares. It is what a row gets from a writer that does not name the column.
 *
 * The policy differs from the one of a table every row of which has an owner in two places. A connection that acts for
 * nobody may write a row of nobody, and reads none back. And the rows that name a person being erased, or the pseudonym
 * that replaces them, are reached whoever they belong to, because an identity's erasure covers every organization and
 * the rows of none. The people are those of app.erased_people, which the application sets around the three
 * statements of an erasure.
 */
final class Version20261229014252 extends AbstractMigration
{
    private const string WITHOUT_ORGANIZATION = "actor_type IN ('anonymous', 'system') AND level <> 'change' "
        . "AND NOT EXISTS (SELECT 1 FROM membership WHERE audit_log.resource_type = 'User' "
        . 'AND membership.user_id = audit_log.resource_id)';

    private const string HOLDS_ROWS_TO_ATTRIBUTE = 'SELECT EXISTS (SELECT 1 FROM audit_log WHERE NOT ('
        . self::WITHOUT_ORGANIZATION . '))';

    private const string OF_THE_ERASED = 'actor_id = ANY (CAST((SELECT people_being_erased()) AS uuid[])) '
        . 'OR resource_id = ANY (CAST((SELECT people_being_erased()) AS uuid[]))';

    #[Override]
    public function getDescription(): string
    {
        return 'Scope audit_log to an organization, with rows of none, and hold it with row-level security.';
    }

    public function up(Schema $schema): void
    {
        $organizations = $this->connection->fetchFirstColumn('SELECT id FROM organization');
        $only = 1 === \count($organizations) ? $organizations[0] : null;

        $this->abortIf(
            null === $only && $this->holds(self::HOLDS_ROWS_TO_ATTRIBUTE),
            'The existing audit trail can be given to an organization only when there is exactly one. '
            . 'With none, provision it past the entrypoint, which migrates first: '
            . 'docker compose run --rm --entrypoint php php bin/console organization:provision "<name>". Then start again.',
        );

        $this->addSql("SELECT set_config('app.organization_id', :only, true)", ['only' => $only ?? '']);
        $this->addSql('ALTER TABLE audit_log ADD organization_id UUID DEFAULT current_organization()');
        $this->addSql("SELECT set_config('app.organization_id', '', true)");
        $this->addSql('UPDATE audit_log SET organization_id = NULL WHERE organization_id IS NOT NULL AND ' . self::WITHOUT_ORGANIZATION);
        $this->addSql('ALTER TABLE audit_log ADD CONSTRAINT fk_audit_log_organization FOREIGN KEY (organization_id) REFERENCES organization (id)');
        $this->addSql('DROP INDEX audit_log_timeline_idx');
        $this->addSql('DROP INDEX audit_log_action_idx');
        $this->addSql('DROP INDEX audit_log_actor_type_idx');
        $this->addSql('DROP INDEX audit_log_level_idx');
        $this->addSql('DROP INDEX idx_audit_log_action_trgm');
        $this->addSql('CREATE INDEX audit_log_organization_timeline_idx ON audit_log (organization_id, occurred_on, id)');
        $this->addSql('CREATE INDEX audit_log_organization_action_idx ON audit_log (organization_id, action, occurred_on, id)');
        $this->addSql('CREATE INDEX audit_log_organization_actor_type_idx ON audit_log (organization_id, actor_type, occurred_on, id)');
        $this->addSql('CREATE INDEX audit_log_organization_level_idx ON audit_log (organization_id, level, occurred_on, id)');

        $this->addSql(<<<'SQL'
            CREATE FUNCTION people_being_erased() RETURNS uuid[]
            LANGUAGE sql STABLE PARALLEL SAFE
            RETURN CASE
                WHEN pg_input_is_valid(current_setting('app.erased_people', true), 'uuid[]')
                THEN CAST(current_setting('app.erased_people', true) AS uuid[])
            END
            SQL);
        $this->addSql('ALTER TABLE audit_log ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE audit_log FORCE ROW LEVEL SECURITY');
        // Each subquery is evaluated once per statement; the bare call would be once per row.
        $this->addSql(
            'CREATE POLICY audit_log_organization ON audit_log '
            . 'USING (organization_id = (SELECT current_organization()) OR ' . self::OF_THE_ERASED . ') '
            . 'WITH CHECK (organization_id IS NOT DISTINCT FROM (SELECT current_organization()) OR ' . self::OF_THE_ERASED . ')',
        );
    }

    #[Override]
    public function down(Schema $schema): void
    {
        $this->abortIf(
            $this->holds('SELECT COUNT(*) <> 1 FROM organization') && (
                $this->holds('SELECT EXISTS (SELECT 1 FROM audit_log WHERE organization_id IS NOT NULL)')
                || $this->holds(self::HOLDS_ROWS_TO_ATTRIBUTE)
            ),
            'The audit trail can go back only while there is exactly one organization: the previous version shows all of it '
            . 'to everybody, and this migration could not say again whose each row is.',
        );

        $this->addSql('DROP POLICY audit_log_organization ON audit_log');
        $this->addSql('ALTER TABLE audit_log NO FORCE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE audit_log DISABLE ROW LEVEL SECURITY');
        $this->addSql('DROP FUNCTION people_being_erased()');
        $this->addSql('DROP INDEX audit_log_organization_timeline_idx');
        $this->addSql('DROP INDEX audit_log_organization_action_idx');
        $this->addSql('DROP INDEX audit_log_organization_actor_type_idx');
        $this->addSql('DROP INDEX audit_log_organization_level_idx');
        $this->addSql('ALTER TABLE audit_log DROP CONSTRAINT fk_audit_log_organization');
        $this->addSql('ALTER TABLE audit_log DROP organization_id');
        $this->addSql('CREATE INDEX audit_log_timeline_idx ON audit_log (occurred_on, id)');
        $this->addSql('CREATE INDEX audit_log_action_idx ON audit_log (action, occurred_on, id)');
        $this->addSql('CREATE INDEX audit_log_actor_type_idx ON audit_log (actor_type, occurred_on)');
        $this->addSql('CREATE INDEX audit_log_level_idx ON audit_log (level, occurred_on)');
        $this->addSql('CREATE INDEX idx_audit_log_action_trgm ON audit_log USING gin (action gin_trgm_ops)');
    }

    private function holds(string $question): bool
    {
        return true === $this->connection->fetchOne($question);
    }
}

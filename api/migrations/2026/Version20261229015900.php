<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * Makes the database show and accept only the memberships, sessions and invitations of the organization a connection
 * acts for, and gives the invitation events the organization of the invitation they are about.
 *
 * These three are also what a request is answered from before anybody knows its organization: the cookie names a
 * session, the link of a mail names an invitation, a sign-in names a person. So each table has a second policy, which
 * lets the rows of one proven id be READ and nothing else: `proven_key()` reads it from a setting of the connection,
 * the way `current_organization()` reads the organization, and is null while nothing is proven. It is `FOR SELECT`, so
 * it neither lets a row be written nor locked: `UPDATE`, `DELETE` and `SELECT … FOR UPDATE` need the other policy too.
 *
 * Every invitation there is provisioned the identity it is for, because an address somebody already had was refused.
 * The new column keeps a default, and it is the answer that shows nobody anything.
 *
 * The invitation events are renumbered as they are given their organization, because `event_store_stream_version_uniq`
 * compares nulls as distinct and may hold the same version twice. From then on the log refuses one that names none.
 *
 * An account without a membership is counted and left: whose it is is written nowhere. It could not sign in before
 * either; what it loses is being seen by an administrator.
 *
 * `down()` refuses while there is more than one organization, whatever they hold: the version it returns to shows every
 * session, invitation and person to everybody, and the history it leaves could not be given back to its owners.
 */
final class Version20261229015900 extends AbstractMigration
{
    /** The columns of each table a proven id may be read by. */
    private const array READ_BY = [
        'membership' => ['user_id'],
        'iam_session' => ['id', 'user_id'],
        'iam_invitation' => ['id', 'invited_user_id'],
    ];

    #[Override]
    public function getDescription(): string
    {
        return 'Hold memberships, sessions and invitations to the organization of the connection.';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(
            $this->holds("SELECT EXISTS (SELECT 1 FROM event_store WHERE aggregate_type = 'Iam.Invitation')")
                && !$this->holds('SELECT COUNT(*) = 1 FROM organization'),
            'The history of the invitations can be given to an organization only when there is exactly one.',
        );
        $this->abortIf(
            $this->holds(
                'SELECT EXISTS (SELECT 1 FROM ('
                . 'SELECT organization_id FROM iam_session UNION ALL SELECT organization_id FROM iam_invitation'
                . ') owned WHERE NOT EXISTS (SELECT 1 FROM organization o WHERE o.id = owned.organization_id))',
            ),
            'A session or an invitation names an organization that does not exist.',
        );
        $ofNoOrganization = $this->connection->fetchOne(
            "SELECT COUNT(*) FROM identity_user u WHERE u.status <> 'REVOKED' "
            . 'AND NOT EXISTS (SELECT 1 FROM membership m WHERE m.user_id = u.id)',
        );
        $this->warnIf(
            0 !== $ofNoOrganization,
            \sprintf(
                '%s account(s) belong to no organization. They are left as they are, cannot sign in, and no '
                . 'administrator sees them any more. List them with identity:membership:missing.',
                \is_int($ofNoOrganization) ? $ofNoOrganization : 'An unknown number of',
            ),
        );

        $this->addSql('ALTER TABLE iam_session ADD CONSTRAINT fk_iam_session_organization FOREIGN KEY (organization_id) REFERENCES organization (id)');
        $this->addSql('CREATE INDEX idx_iam_session_organization_id ON iam_session (organization_id)');
        $this->addSql('ALTER TABLE iam_invitation ADD CONSTRAINT fk_iam_invitation_organization FOREIGN KEY (organization_id) REFERENCES organization (id)');
        $this->addSql('CREATE INDEX idx_iam_invitation_organization_invited_user ON iam_invitation (organization_id, invited_user_id)');

        $this->addSql('ALTER TABLE iam_invitation ADD provisions_identity BOOLEAN DEFAULT FALSE NOT NULL');
        $this->addSql('UPDATE iam_invitation SET provisions_identity = TRUE');

        $this->addSql(<<<'SQL'
            UPDATE event_store e
            SET tenant_id = (SELECT id FROM organization), aggregate_version = numbered.version
            FROM (
                SELECT sequence, ROW_NUMBER() OVER (PARTITION BY aggregate_id ORDER BY sequence) AS version
                FROM event_store
                WHERE aggregate_type = 'Iam.Invitation'
            ) numbered
            WHERE e.sequence = numbered.sequence
            SQL);
        $this->addSql("ALTER TABLE event_store ADD CONSTRAINT event_store_iam_invitation_has_organization CHECK (aggregate_type <> 'Iam.Invitation' OR tenant_id IS NOT NULL)");

        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION proven_key() RETURNS uuid
            LANGUAGE sql STABLE PARALLEL SAFE
            RETURN CASE
                WHEN pg_input_is_valid(current_setting('app.proven_key', true), 'uuid')
                THEN CAST(current_setting('app.proven_key', true) AS uuid)
            END
            SQL);

        foreach (self::READ_BY as $table => $columns) {
            $this->addSql(\sprintf('ALTER TABLE %s ENABLE ROW LEVEL SECURITY', $table));
            $this->addSql(\sprintf('ALTER TABLE %s FORCE ROW LEVEL SECURITY', $table));
            // The subqueries are evaluated once per statement; the bare calls would be once per row.
            $this->addSql(\sprintf(
                'CREATE POLICY %1$s_organization ON %1$s '
                . 'USING (organization_id = (SELECT current_organization())) '
                . 'WITH CHECK (organization_id = (SELECT current_organization()))',
                $table,
            ));
            $this->addSql(\sprintf(
                'CREATE POLICY %1$s_proven_key ON %1$s FOR SELECT USING (%2$s)',
                $table,
                \implode(' OR ', \array_map(
                    static fn (string $column): string => $column . ' = (SELECT proven_key())',
                    $columns,
                )),
            ));
        }
    }

    #[Override]
    public function down(Schema $schema): void
    {
        $this->abortIf(
            !$this->holds('SELECT COUNT(*) = 1 FROM organization')
                && $this->holds(
                    'SELECT EXISTS (SELECT 1 FROM organization) '
                    . "OR EXISTS (SELECT 1 FROM event_store WHERE aggregate_type = 'Iam.Invitation')",
                ),
            'With more than one organization the previous version shows everybody the people of each, '
            . 'and this one could not be applied again.',
        );

        foreach (\array_keys(self::READ_BY) as $table) {
            $this->addSql(\sprintf('DROP POLICY %1$s_proven_key ON %1$s', $table));
            $this->addSql(\sprintf('DROP POLICY %1$s_organization ON %1$s', $table));
            $this->addSql(\sprintf('ALTER TABLE %s NO FORCE ROW LEVEL SECURITY', $table));
            $this->addSql(\sprintf('ALTER TABLE %s DISABLE ROW LEVEL SECURITY', $table));
        }

        $this->addSql('DROP FUNCTION proven_key()');

        $this->addSql('ALTER TABLE event_store DROP CONSTRAINT event_store_iam_invitation_has_organization');
        $this->addSql("UPDATE event_store SET tenant_id = NULL WHERE aggregate_type = 'Iam.Invitation'");

        $this->addSql('ALTER TABLE iam_invitation DROP COLUMN provisions_identity');
        $this->addSql('DROP INDEX idx_iam_invitation_organization_invited_user');
        $this->addSql('ALTER TABLE iam_invitation DROP CONSTRAINT fk_iam_invitation_organization');
        $this->addSql('DROP INDEX idx_iam_session_organization_id');
        $this->addSql('ALTER TABLE iam_session DROP CONSTRAINT fk_iam_session_organization');
    }

    private function holds(string $question): bool
    {
        return true === $this->connection->fetchOne($question);
    }
}

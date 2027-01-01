<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * Writes what a policy admits beside the rows of the organization so that it does not mislead the planner, and indexes
 * the type of record an audit row is about.
 *
 * A statement names its organization and the policy names it again. PostgreSQL folds two equalities with one column into
 * one, but not an equality and an `OR`: it multiplies them, so it expected the rows of an organization divided by the
 * number of organizations, and read and sorted a whole audit trail to show its first page.
 *
 * `NULLIF(<condition>, false) IS NOT NULL` is true when the condition is, and false when it is false or unknown, which is
 * what a policy refuses. The planner has no statistics about it and takes it for nearly always true, so the `OR` it is
 * in no longer counts. The rows admitted are the same; the writes, whose condition does not change, too.
 *
 * **The application goes on writing while this waits for its locks**, and it writes the audit row last in nearly every
 * transaction, so `audit_log` is last here too; the others are in the order an accepted invitation and a sign-in take
 * them. One erasure takes the audit trail before the sessions, so no order suits every writer, and the limits below make
 * this migration the one that gives way. It then leaves nothing behind and can be run again.
 *
 * The index is built with the table locked, 2 s for 1.7 million rows. Over a large one, build it beforehand with
 * `CREATE INDEX CONCURRENTLY` and the same name and columns, and this finds it there. One that was interrupted has the
 * name too and is never read, so this refuses it.
 */
final class Version20261230120000 extends AbstractMigration
{
    private const array PROVEN_KEY = [
        'iam_invitation' => 'id = (SELECT proven_key()) OR invited_user_id = (SELECT proven_key())',
        'membership' => 'user_id = (SELECT proven_key())',
        'iam_session' => 'id = (SELECT proven_key()) OR user_id = (SELECT proven_key())',
        'image' => 'organization_id IS NULL AND id = (SELECT proven_key())',
    ];

    private const string OF_THE_ERASED = 'actor_id = ANY (CAST((SELECT people_being_erased()) AS uuid[])) '
        . 'OR resource_id = ANY (CAST((SELECT people_being_erased()) AS uuid[]))';

    #[Override]
    public function getDescription(): string
    {
        return 'Let the planner estimate an organization\'s rows under a policy, and index the type of record of an audit row.';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(
            false !== $this->connection->fetchOne(
                "SELECT 1 FROM pg_index WHERE indexrelid = to_regclass('audit_log_organization_resource_type_idx') "
                . 'AND NOT indisvalid',
            ),
            'audit_log_organization_resource_type_idx is unfinished: drop it, then run this again.',
        );
        $this->giveWayToTheApplication();
        $this->rewrite(static fn (string $condition): string => \sprintf('NULLIF(%s, false) IS NOT NULL', $condition));
        $this->addSql(
            'CREATE INDEX IF NOT EXISTS audit_log_organization_resource_type_idx '
            . 'ON audit_log (organization_id, resource_type, occurred_on, id)',
        );
        $this->stopGivingWay();
    }

    #[Override]
    public function down(Schema $schema): void
    {
        $this->giveWayToTheApplication();
        $this->rewrite(static fn (string $condition): string => $condition);
        $this->addSql('DROP INDEX IF EXISTS audit_log_organization_resource_type_idx');
        $this->stopGivingWay();
    }

    /**
     * It waits less for a lock than PostgreSQL does before it looks for a deadlock (1 s), so a request that waits for
     * this migration is almost never the one ended, and requests do not queue for long behind it. An automatic vacuum
     * gives way only to who looks for a deadlock, so this looks sooner, where its role may say so. Where it may not, and
     * in the last moments of that second, the request can still be the one.
     */
    private function giveWayToTheApplication(): void
    {
        $this->addSql("SET LOCAL lock_timeout = '800ms'");
        $this->addSql(
            "SELECT set_config('deadlock_timeout', '100ms', true) "
            . "WHERE has_parameter_privilege('deadlock_timeout', 'SET')",
        );
    }

    /** Several migrations may share one transaction, and the limits are this one's. */
    private function stopGivingWay(): void
    {
        $this->addSql('SET LOCAL lock_timeout TO DEFAULT');
        $this->addSql(
            "SELECT set_config('deadlock_timeout', reset_val, true) FROM pg_settings "
            . "WHERE name = 'deadlock_timeout' AND has_parameter_privilege('deadlock_timeout', 'SET')",
        );
    }

    /**
     * @param callable(string): string $as
     */
    private function rewrite(callable $as): void
    {
        foreach (self::PROVEN_KEY as $table => $condition) {
            $this->addSql(\sprintf('ALTER POLICY %1$s_proven_key ON %1$s USING (%2$s)', $table, $as($condition)));
        }

        $this->addSql(\sprintf(
            'ALTER POLICY audit_log_organization ON audit_log '
            . 'USING (organization_id = (SELECT current_organization()) OR %s)',
            $as(self::OF_THE_ERASED),
        ));
    }
}

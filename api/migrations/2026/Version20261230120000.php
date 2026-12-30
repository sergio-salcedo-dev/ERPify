<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * Writes what a policy admits beside the rows of the organization so that it does not mislead the planner.
 *
 * A statement names its organization and the policy names it again. PostgreSQL folds two equalities with one column into
 * one, but not an equality and an `OR`: it multiplies them, so it expected the rows of an organization divided by the
 * number of organizations, and read and sorted a whole audit trail to show its first page.
 *
 * `NULLIF(<condition>, false) IS NOT NULL` is true when the condition is, and false when it is false or unknown, which is
 * what a policy refuses. The planner has no statistics about it and takes it for nearly always true, so the `OR` it is
 * in no longer counts. The rows admitted are the same; the writes, whose condition does not change, too.
 *
 * It locks each of the five tables until it commits, and rewrites none.
 */
final class Version20261230120000 extends AbstractMigration
{
    private const array PROVEN_KEY = [
        'image' => 'organization_id IS NULL AND id = (SELECT proven_key())',
        'iam_invitation' => 'id = (SELECT proven_key()) OR invited_user_id = (SELECT proven_key())',
        'iam_session' => 'id = (SELECT proven_key()) OR user_id = (SELECT proven_key())',
        'membership' => 'user_id = (SELECT proven_key())',
    ];

    private const string OF_THE_ERASED = 'actor_id = ANY (CAST((SELECT people_being_erased()) AS uuid[])) '
        . 'OR resource_id = ANY (CAST((SELECT people_being_erased()) AS uuid[]))';

    #[Override]
    public function getDescription(): string
    {
        return 'Let the planner estimate the rows of an organization where a policy admits others beside them.';
    }

    public function up(Schema $schema): void
    {
        $this->rewrite(static fn (string $condition): string => \sprintf('NULLIF(%s, false) IS NOT NULL', $condition));
    }

    #[Override]
    public function down(Schema $schema): void
    {
        $this->rewrite(static fn (string $condition): string => $condition);
    }

    /**
     * @param callable(string): string $as
     */
    private function rewrite(callable $as): void
    {
        $this->addSql(\sprintf(
            'ALTER POLICY audit_log_organization ON audit_log '
            . 'USING (organization_id = (SELECT current_organization()) OR %s)',
            $as(self::OF_THE_ERASED),
        ));

        foreach (self::PROVEN_KEY as $table => $condition) {
            $this->addSql(\sprintf('ALTER POLICY %1$s_proven_key ON %1$s USING (%2$s)', $table, $as($condition)));
        }
    }
}

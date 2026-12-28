<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * Makes the database show and accept only the banks and the bank totals of the organization a connection acts for.
 *
 * `current_organization()` reads it from the setting the application keeps on its connection. Unset, empty or not a
 * UUID, it is null, which no row equals: such a connection reads no row and writes none, and gets no error a caller
 * could mistake for something else.
 *
 * The policies name no role, so they hold every one the server applies policies to. A superuser and a role with
 * `BYPASSRLS` are not among them.
 */
final class Version20261228230000 extends AbstractMigration
{
    private const array TABLES = ['bank', 'bank_count'];

    #[Override]
    public function getDescription(): string
    {
        return 'Hold bank and bank_count to the organization of the connection with row-level security.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION current_organization() RETURNS uuid
            LANGUAGE sql STABLE PARALLEL SAFE
            RETURN CASE
                WHEN pg_input_is_valid(current_setting('app.organization_id', true), 'uuid')
                THEN CAST(current_setting('app.organization_id', true) AS uuid)
            END
            SQL);

        foreach (self::TABLES as $table) {
            $this->addSql(\sprintf('ALTER TABLE %s ENABLE ROW LEVEL SECURITY', $table));
            $this->addSql(\sprintf('ALTER TABLE %s FORCE ROW LEVEL SECURITY', $table));
            // The subquery is evaluated once per statement; the bare call would be once per row.
            $this->addSql(\sprintf(
                'CREATE POLICY %1$s_organization ON %1$s '
                . 'USING (organization_id = (SELECT current_organization())) '
                . 'WITH CHECK (organization_id = (SELECT current_organization()))',
                $table,
            ));
        }
    }

    #[Override]
    public function down(Schema $schema): void
    {
        foreach (self::TABLES as $table) {
            $this->addSql(\sprintf('DROP POLICY %1$s_organization ON %1$s', $table));
            $this->addSql(\sprintf('ALTER TABLE %s NO FORCE ROW LEVEL SECURITY', $table));
            $this->addSql(\sprintf('ALTER TABLE %s DISABLE ROW LEVEL SECURITY', $table));
        }

        $this->addSql('DROP FUNCTION current_organization()');
    }
}

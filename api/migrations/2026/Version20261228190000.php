<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * Gives every bank, every bank total and every stored bank event the organization it belongs to, and makes a bank's
 * name and short code unique within it.
 *
 * What exists is given the installation's only organization, so `up()` refuses an installation that holds banks or bank
 * events and not exactly one organization. An empty one migrates whatever it holds.
 *
 * The bank events are renumbered as they are given their organization. `event_store_stream_version_uniq` compares nulls as
 * distinct, so while they had none two concurrent writers may have recorded the same version; with one the index refuses
 * the pair. The numbers follow `sequence`, the order the log is read in, and nothing reads the old ones.
 *
 * From then on the log refuses a bank event that names no organization. The previous image writes them, and one that
 * lands stops the projections, which run inside every sign-in: that image can neither create, change nor delete a bank
 * until `down()` has run.
 *
 * `down()` refuses while the banks or their events belong to more than one organization, whether or not two of them
 * share a short code: the version it returns to shows every bank to everybody, and the owner of an event would be
 * lost. It leaves the events renumbered.
 */
final class Version20261228190000 extends AbstractMigration
{
    #[Override]
    public function getDescription(): string
    {
        return 'Scope bank, bank_count and the stored bank events to an organization.';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(
            $this->holds("SELECT EXISTS (SELECT 1 FROM bank) OR EXISTS (SELECT 1 FROM event_store WHERE aggregate_type = 'Backoffice.Bank')")
                && !$this->holds('SELECT COUNT(*) = 1 FROM organization'),
            'The existing banks can be given to an organization only when there is exactly one. '
            . 'With none, provision it past the entrypoint, which migrates first: '
            . 'docker compose run --rm --entrypoint php php bin/console organization:provision "<name>". Then start again.',
        );

        $this->addSql('ALTER TABLE bank ADD organization_id UUID');
        $this->addSql('UPDATE bank SET organization_id = (SELECT id FROM organization)');
        $this->addSql('ALTER TABLE bank ALTER organization_id SET NOT NULL');
        $this->addSql('ALTER TABLE bank ADD CONSTRAINT fk_bank_organization FOREIGN KEY (organization_id) REFERENCES organization (id)');
        $this->addSql('DROP INDEX uniq_d860bf7ae1b35095');
        $this->addSql('DROP INDEX uniq_d860bf7a3ee4b093');
        $this->addSql('DROP INDEX idx_bank_created_at_id');
        $this->addSql('DROP INDEX idx_bank_updated_at_id');
        $this->addSql('CREATE UNIQUE INDEX uniq_bank_organization_name_normalized ON bank (organization_id, name_normalized)');
        $this->addSql('CREATE UNIQUE INDEX uniq_bank_organization_short_name ON bank (organization_id, short_name)');
        $this->addSql('CREATE INDEX idx_bank_organization_created_at_id ON bank (organization_id, created_at, id)');
        $this->addSql('CREATE INDEX idx_bank_organization_updated_at_id ON bank (organization_id, updated_at, id)');

        $this->addSql(<<<'SQL'
            CREATE TEMPORARY TABLE bank_count_before ON COMMIT DROP AS
            SELECT o.id AS organization_id, c.total, c.updated_at
            FROM bank_count c CROSS JOIN organization o
            WHERE (SELECT COUNT(*) FROM organization) = 1
            SQL);
        $this->addSql('DROP TABLE bank_count');
        $this->addSql(<<<'SQL'
            CREATE TABLE bank_count (
                organization_id UUID NOT NULL,
                total INT DEFAULT 0 NOT NULL,
                updated_at TIMESTAMP(6) WITH TIME ZONE NOT NULL,
                PRIMARY KEY (organization_id)
            )
            SQL);
        $this->addSql('ALTER TABLE bank_count ADD CONSTRAINT fk_bank_count_organization FOREIGN KEY (organization_id) REFERENCES organization (id)');
        $this->addSql('INSERT INTO bank_count (organization_id, total, updated_at) SELECT organization_id, total, updated_at FROM bank_count_before');

        $this->addSql(<<<'SQL'
            UPDATE event_store e
            SET tenant_id = (SELECT id FROM organization), aggregate_version = numbered.version
            FROM (
                SELECT sequence, ROW_NUMBER() OVER (PARTITION BY aggregate_id ORDER BY sequence) AS version
                FROM event_store
                WHERE aggregate_type = 'Backoffice.Bank'
            ) numbered
            WHERE e.sequence = numbered.sequence
            SQL);
        $this->addSql("ALTER TABLE event_store ADD CONSTRAINT event_store_bank_has_organization CHECK (aggregate_type <> 'Backoffice.Bank' OR tenant_id IS NOT NULL)");
    }

    #[Override]
    public function down(Schema $schema): void
    {
        $this->abortIf(
            $this->holds(
                'SELECT COUNT(DISTINCT organization_id) > 1 FROM ('
                . 'SELECT organization_id FROM bank '
                . "UNION ALL SELECT tenant_id FROM event_store WHERE aggregate_type = 'Backoffice.Bank'"
                . ') owners',
            ),
            'The banks, or their history, belong to more than one organization, and the previous version shows every bank to everybody.',
        );

        $this->addSql('ALTER TABLE event_store DROP CONSTRAINT event_store_bank_has_organization');
        $this->addSql("UPDATE event_store SET tenant_id = NULL WHERE aggregate_type = 'Backoffice.Bank'");

        $this->addSql(<<<'SQL'
            CREATE TEMPORARY TABLE bank_count_before ON COMMIT DROP AS
            SELECT SUM(total)::INT AS total, MAX(updated_at) AS updated_at FROM bank_count HAVING COUNT(*) > 0
            SQL);
        $this->addSql('DROP TABLE bank_count');
        $this->addSql(<<<'SQL'
            CREATE TABLE bank_count (
                id SMALLINT DEFAULT 1 NOT NULL,
                total INT DEFAULT 0 NOT NULL,
                updated_at TIMESTAMP(6) WITH TIME ZONE NOT NULL,
                PRIMARY KEY (id)
            )
            SQL);
        $this->addSql('INSERT INTO bank_count (id, total, updated_at) SELECT 1, total, updated_at FROM bank_count_before');

        $this->addSql('DROP INDEX uniq_bank_organization_name_normalized');
        $this->addSql('DROP INDEX uniq_bank_organization_short_name');
        $this->addSql('DROP INDEX idx_bank_organization_created_at_id');
        $this->addSql('DROP INDEX idx_bank_organization_updated_at_id');
        $this->addSql('ALTER TABLE bank DROP CONSTRAINT fk_bank_organization');
        $this->addSql('ALTER TABLE bank DROP organization_id');
        $this->addSql('CREATE UNIQUE INDEX uniq_d860bf7ae1b35095 ON bank (name_normalized)');
        $this->addSql('CREATE UNIQUE INDEX uniq_d860bf7a3ee4b093 ON bank (short_name)');
        $this->addSql('CREATE INDEX idx_bank_created_at_id ON bank (created_at, id)');
        $this->addSql('CREATE INDEX idx_bank_updated_at_id ON bank (updated_at, id)');
    }

    private function holds(string $question): bool
    {
        return true === $this->connection->fetchOne($question);
    }
}

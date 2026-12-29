<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * Gives every bank account, every link to its evidence and every stored bank account event the organization it belongs
 * to, makes an IBAN unique within it, and holds both tables to the organization of the connection.
 *
 * What exists is given the installation's only organization, so `up()` refuses an installation that holds accounts or
 * account events and not exactly one organization. An empty one migrates whatever it holds.
 *
 * The keys from an account to its bank and from a piece of evidence to its account cover the organization as well: a
 * foreign key is checked past every policy, so one on the id alone would accept another organization's row.
 *
 * The trigram index of the holder's name goes. Its operators are not leakproof, so behind a policy the server never uses
 * them to search an index, and every reader of the application is behind it. `down()` builds it again.
 *
 * The account events are renumbered as they are given their organization: `event_store_stream_version_uniq` compares
 * nulls as distinct, so while they had none two concurrent writers may have recorded the same version. From then on the
 * log refuses an account event that names no organization, which the previous image writes: that image can neither
 * create, change nor delete an account until `down()` has run.
 *
 * `down()` refuses on the same condition, whoever the accounts belong to: the version it returns to shows every account
 * to everybody, and with a second organization there `up()` would refuse for ever after. It leaves the events renumbered.
 */
final class Version20261229020000 extends AbstractMigration
{
    private const array TABLES = ['bank_account', 'bank_account_evidence'];

    #[Override]
    public function getDescription(): string
    {
        return 'Scope bank_account, bank_account_evidence and the stored bank account events to an organization.';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(
            $this->holdsAccountsWithoutOneOwner(),
            'The existing bank accounts can be given to an organization only when there is exactly one.',
        );

        $this->addSql('ALTER TABLE bank_account ADD organization_id UUID');
        $this->addSql('UPDATE bank_account SET organization_id = (SELECT id FROM organization)');
        $this->addSql('ALTER TABLE bank_account ALTER organization_id SET NOT NULL');
        $this->addSql('ALTER TABLE bank_account ADD CONSTRAINT fk_bank_account_organization FOREIGN KEY (organization_id) REFERENCES organization (id)');

        $this->addSql('ALTER TABLE bank_account_evidence ADD organization_id UUID');
        $this->addSql('UPDATE bank_account_evidence SET organization_id = (SELECT id FROM organization)');
        $this->addSql('ALTER TABLE bank_account_evidence ALTER organization_id SET NOT NULL');
        $this->addSql('ALTER TABLE bank_account_evidence ADD CONSTRAINT fk_bank_account_evidence_organization FOREIGN KEY (organization_id) REFERENCES organization (id)');

        $this->addSql('CREATE UNIQUE INDEX uniq_bank_organization_id ON bank (organization_id, id)');

        $this->addSql('ALTER TABLE bank_account DROP CONSTRAINT fk_53a23e0a11c8fb41');
        $this->addSql('DROP INDEX idx_53a23e0a11c8fb41');
        $this->addSql('DROP INDEX uniq_53a23e0afad56e62');
        $this->addSql('DROP INDEX idx_bank_account_holder_name_trgm');
        $this->addSql('CREATE UNIQUE INDEX uniq_bank_account_organization_id ON bank_account (organization_id, id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_bank_account_organization_iban ON bank_account (organization_id, iban)');
        $this->addSql('CREATE INDEX idx_bank_account_organization_bank ON bank_account (organization_id, bank_id)');
        $this->addSql('CREATE INDEX idx_bank_account_organization_holder_name_id ON bank_account (organization_id, holder_name, id)');
        $this->addSql('CREATE INDEX idx_bank_account_organization_created_at_id ON bank_account (organization_id, created_at, id)');
        $this->addSql('CREATE INDEX idx_bank_account_organization_updated_at_id ON bank_account (organization_id, updated_at, id)');
        $this->addSql('ALTER TABLE bank_account ADD CONSTRAINT fk_bank_account_organization_bank FOREIGN KEY (organization_id, bank_id) REFERENCES bank (organization_id, id)');

        $this->addSql('ALTER TABLE bank_account_evidence DROP CONSTRAINT fk_bank_account_evidence_account');
        $this->addSql('DROP INDEX idx_7de661bf12cb990c');
        $this->addSql('CREATE INDEX idx_bank_account_evidence_organization_account ON bank_account_evidence (organization_id, bank_account_id)');
        $this->addSql('ALTER TABLE bank_account_evidence ADD CONSTRAINT fk_bank_account_evidence_organization_account FOREIGN KEY (organization_id, bank_account_id) REFERENCES bank_account (organization_id, id)');

        $this->addSql(<<<'SQL'
            UPDATE event_store e
            SET tenant_id = (SELECT id FROM organization), aggregate_version = numbered.version
            FROM (
                SELECT sequence, ROW_NUMBER() OVER (PARTITION BY aggregate_id ORDER BY sequence) AS version
                FROM event_store
                WHERE aggregate_type = 'Backoffice.BankAccount'
            ) numbered
            WHERE e.sequence = numbered.sequence
            SQL);
        $this->addSql("ALTER TABLE event_store ADD CONSTRAINT event_store_bank_account_has_organization CHECK (aggregate_type <> 'Backoffice.BankAccount' OR tenant_id IS NOT NULL)");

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
        $this->abortIf(
            $this->holdsAccountsWithoutOneOwner(),
            'There are bank accounts, or their history, and more than one organization: the previous version shows every account to everybody, and this migration could not be run again.',
        );

        foreach (self::TABLES as $table) {
            $this->addSql(\sprintf('DROP POLICY %1$s_organization ON %1$s', $table));
            $this->addSql(\sprintf('ALTER TABLE %s NO FORCE ROW LEVEL SECURITY', $table));
            $this->addSql(\sprintf('ALTER TABLE %s DISABLE ROW LEVEL SECURITY', $table));
        }

        $this->addSql('ALTER TABLE event_store DROP CONSTRAINT event_store_bank_account_has_organization');
        $this->addSql("UPDATE event_store SET tenant_id = NULL WHERE aggregate_type = 'Backoffice.BankAccount'");

        $this->addSql('ALTER TABLE bank_account_evidence DROP CONSTRAINT fk_bank_account_evidence_organization_account');
        $this->addSql('ALTER TABLE bank_account DROP CONSTRAINT fk_bank_account_organization_bank');

        // The column takes with it every constraint and index it is part of.
        foreach (self::TABLES as $table) {
            $this->addSql(\sprintf('ALTER TABLE %s DROP organization_id', $table));
        }

        $this->addSql('DROP INDEX uniq_bank_organization_id');

        $this->addSql('CREATE INDEX idx_53a23e0a11c8fb41 ON bank_account (bank_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_53a23e0afad56e62 ON bank_account (iban)');
        $this->addSql('CREATE INDEX idx_bank_account_holder_name_trgm ON bank_account USING gin (holder_name_normalized gin_trgm_ops)');
        $this->addSql('ALTER TABLE bank_account ADD CONSTRAINT fk_53a23e0a11c8fb41 FOREIGN KEY (bank_id) REFERENCES bank (id)');

        $this->addSql('CREATE INDEX idx_7de661bf12cb990c ON bank_account_evidence (bank_account_id)');
        $this->addSql('ALTER TABLE bank_account_evidence ADD CONSTRAINT fk_bank_account_evidence_account FOREIGN KEY (bank_account_id) REFERENCES bank_account (id)');
    }

    /** The state neither direction can leave: `up()` would not know whose the accounts are. */
    private function holdsAccountsWithoutOneOwner(): bool
    {
        return true === $this->connection->fetchOne(
            '(SELECT (EXISTS (SELECT 1 FROM bank_account) '
            . "OR EXISTS (SELECT 1 FROM event_store WHERE aggregate_type = 'Backoffice.BankAccount')) "
            . 'AND (SELECT COUNT(*) <> 1 FROM organization))',
        );
    }
}

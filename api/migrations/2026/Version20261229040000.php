<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * Gives the documents, their series, their custody rows and the upload intents to the only organization there is, and
 * holds each table to the organization of the connection.
 *
 * The keys from a document to its series and its predecessor, and from a custody row and a bank account's evidence to
 * their document, cover the organization as well: a foreign key is checked past every policy, so one on the id alone would accept another
 * organization's row.
 *
 * On these four a connection that names no organization is refused with an error, and not answered with no rows as on
 * the other tables: a sweep deletes the staged object or the preview of a document it does not find, so "no row" read by
 * whoever cannot see the row would be a deletion. The error comes from `required_organization()`, evaluated when a
 * statement first needs the organization. One that meets no row may therefore answer empty, which is then the truth.
 */
final class Version20261229040000 extends AbstractMigration
{
    private const array TABLES = ['document', 'document_series', 'document_custody', 'upload_intent'];

    #[Override]
    public function getDescription(): string
    {
        return 'Scope document, document_series, document_custody and upload_intent to an organization.';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(
            $this->holdsRowsWithoutOneOwner(),
            'The existing documents can be given to an organization only when there is exactly one. '
            . 'With none, provision it past the entrypoint, which migrates first: '
            . 'docker compose run --rm --entrypoint php php bin/console organization:provision "<name>". Then start again.',
        );

        $this->addSql('ALTER TABLE document_series ADD organization_id UUID');
        $this->addSql('ALTER TABLE document ADD organization_id UUID');
        $this->addSql('ALTER TABLE document_custody ADD organization_id UUID');
        $this->addSql('ALTER TABLE upload_intent ADD organization_id UUID');
        $this->addSql('UPDATE document_series SET organization_id = (SELECT id FROM organization)');
        $this->addSql('UPDATE document SET organization_id = (SELECT id FROM organization)');
        $this->addSql('UPDATE document_custody SET organization_id = (SELECT id FROM organization)');
        $this->addSql('UPDATE upload_intent SET organization_id = (SELECT id FROM organization)');
        $this->addSql('ALTER TABLE document_series ALTER organization_id SET NOT NULL');
        $this->addSql('ALTER TABLE document ALTER organization_id SET NOT NULL');
        $this->addSql('ALTER TABLE document_custody ALTER organization_id SET NOT NULL');
        $this->addSql('ALTER TABLE upload_intent ALTER organization_id SET NOT NULL');
        $this->addSql('ALTER TABLE document_series ADD CONSTRAINT fk_document_series_organization FOREIGN KEY (organization_id) REFERENCES organization (id)');
        $this->addSql('ALTER TABLE document ADD CONSTRAINT fk_document_organization FOREIGN KEY (organization_id) REFERENCES organization (id)');
        $this->addSql('ALTER TABLE document_custody ADD CONSTRAINT fk_document_custody_organization FOREIGN KEY (organization_id) REFERENCES organization (id)');
        $this->addSql('ALTER TABLE upload_intent ADD CONSTRAINT fk_upload_intent_organization FOREIGN KEY (organization_id) REFERENCES organization (id)');

        $this->addSql('DROP INDEX uniq_document_idempotency_key_hash');
        $this->addSql('DROP INDEX idx_document_created_at_id');
        $this->addSql('DROP INDEX uniq_upload_intent_key_hash');
        $this->addSql('CREATE UNIQUE INDEX uniq_document_organization_idempotency_key_hash ON document (organization_id, idempotency_key_hash)');
        $this->addSql('CREATE INDEX idx_document_organization_created_at_id ON document (organization_id, created_at, id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_upload_intent_organization_key_hash ON upload_intent (organization_id, key_hash)');

        $this->addSql('ALTER TABLE document DROP CONSTRAINT fk_document_series');
        $this->addSql('ALTER TABLE document DROP CONSTRAINT fk_document_predecessor');
        $this->addSql('ALTER TABLE document_custody DROP CONSTRAINT fk_document_custody_document');
        $this->addSql('DROP INDEX idx_d8698a765278319c');
        $this->addSql('DROP INDEX idx_d8698a7668c90015');
        $this->addSql('DROP INDEX idx_e95ef55ac33f7837');
        $this->addSql('CREATE UNIQUE INDEX uniq_document_series_organization_id ON document_series (organization_id, id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_document_organization_id ON document (organization_id, id)');
        $this->addSql('CREATE INDEX idx_document_organization_series ON document (organization_id, series_id)');
        $this->addSql('CREATE INDEX idx_document_organization_predecessor ON document (organization_id, predecessor_id)');
        $this->addSql('CREATE INDEX idx_document_custody_organization_document ON document_custody (organization_id, document_id)');
        $this->addSql('ALTER TABLE document ADD CONSTRAINT fk_document_organization_series FOREIGN KEY (organization_id, series_id) REFERENCES document_series (organization_id, id)');
        $this->addSql('ALTER TABLE document ADD CONSTRAINT fk_document_organization_predecessor FOREIGN KEY (organization_id, predecessor_id) REFERENCES document (organization_id, id)');
        $this->addSql('ALTER TABLE document_custody ADD CONSTRAINT fk_document_custody_organization_document FOREIGN KEY (organization_id, document_id) REFERENCES document (organization_id, id)');
        $this->addSql('ALTER TABLE bank_account_evidence DROP CONSTRAINT fk_bank_account_evidence_document');
        $this->addSql('ALTER TABLE bank_account_evidence ADD CONSTRAINT fk_bank_account_evidence_organization_document FOREIGN KEY (organization_id, document_id) REFERENCES document (organization_id, id)');

        $this->addSql('DROP INDEX idx_document_scan_due');
        $this->addSql("CREATE INDEX idx_document_organization_scan_due ON document (organization_id, next_scan_at, id) WHERE state = 'received' AND promoted_at IS NOT NULL");

        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION required_organization() RETURNS uuid
            LANGUAGE plpgsql STABLE PARALLEL SAFE
            AS $$
            DECLARE
                organization uuid := current_organization();
            BEGIN
                IF organization IS NULL THEN
                    RAISE insufficient_privilege USING MESSAGE = 'this connection acts for no organization';
                END IF;

                RETURN organization;
            END
            $$
            SQL);

        foreach (self::TABLES as $table) {
            $this->addSql(\sprintf('ALTER TABLE %s ENABLE ROW LEVEL SECURITY', $table));
            $this->addSql(\sprintf('ALTER TABLE %s FORCE ROW LEVEL SECURITY', $table));
            // The subquery is evaluated once per statement; the bare call would be once per row.
            $this->addSql(\sprintf(
                'CREATE POLICY %1$s_organization ON %1$s '
                . 'USING (organization_id = (SELECT required_organization())) '
                . 'WITH CHECK (organization_id = (SELECT required_organization()))',
                $table,
            ));
        }
    }

    #[Override]
    public function down(Schema $schema): void
    {
        $this->abortIf(
            $this->holdsRowsWithoutOneOwner(),
            'There are documents, or uploads in flight, and more than one organization: the previous version shows every document to everybody, and this migration could not be run again.',
        );

        foreach (self::TABLES as $table) {
            $this->addSql(\sprintf('DROP POLICY %1$s_organization ON %1$s', $table));
            $this->addSql(\sprintf('ALTER TABLE %s NO FORCE ROW LEVEL SECURITY', $table));
            $this->addSql(\sprintf('ALTER TABLE %s DISABLE ROW LEVEL SECURITY', $table));
        }

        $this->addSql('DROP FUNCTION required_organization()');

        $this->addSql('DROP INDEX uniq_document_organization_idempotency_key_hash');
        $this->addSql('DROP INDEX idx_document_organization_created_at_id');
        $this->addSql('DROP INDEX uniq_upload_intent_organization_key_hash');
        $this->addSql('ALTER TABLE bank_account_evidence DROP CONSTRAINT fk_bank_account_evidence_organization_document');
        $this->addSql('ALTER TABLE document_custody DROP CONSTRAINT fk_document_custody_organization_document');
        $this->addSql('ALTER TABLE document DROP CONSTRAINT fk_document_organization_predecessor');
        $this->addSql('ALTER TABLE document DROP CONSTRAINT fk_document_organization_series');
        $this->addSql('DROP INDEX idx_document_organization_scan_due');
        $this->addSql('DROP INDEX idx_document_custody_organization_document');
        $this->addSql('DROP INDEX idx_document_organization_predecessor');
        $this->addSql('DROP INDEX idx_document_organization_series');
        $this->addSql('DROP INDEX uniq_document_organization_id');
        $this->addSql('DROP INDEX uniq_document_series_organization_id');
        $this->addSql('ALTER TABLE document_custody DROP CONSTRAINT fk_document_custody_organization');
        $this->addSql('ALTER TABLE upload_intent DROP CONSTRAINT fk_upload_intent_organization');
        $this->addSql('ALTER TABLE document DROP CONSTRAINT fk_document_organization');
        $this->addSql('ALTER TABLE document_series DROP CONSTRAINT fk_document_series_organization');
        $this->addSql('ALTER TABLE document_custody DROP organization_id');
        $this->addSql('ALTER TABLE upload_intent DROP organization_id');
        $this->addSql('ALTER TABLE document DROP organization_id');
        $this->addSql('ALTER TABLE document_series DROP organization_id');
        $this->addSql('CREATE UNIQUE INDEX uniq_document_idempotency_key_hash ON document (idempotency_key_hash)');
        $this->addSql('CREATE INDEX idx_document_created_at_id ON document (created_at, id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_upload_intent_key_hash ON upload_intent (key_hash)');
        $this->addSql('CREATE INDEX idx_d8698a765278319c ON document (series_id)');
        $this->addSql('CREATE INDEX idx_d8698a7668c90015 ON document (predecessor_id)');
        $this->addSql('CREATE INDEX idx_e95ef55ac33f7837 ON document_custody (document_id)');
        $this->addSql("CREATE INDEX idx_document_scan_due ON document (next_scan_at) WHERE state = 'received' AND promoted_at IS NOT NULL");
        $this->addSql('ALTER TABLE document ADD CONSTRAINT fk_document_series FOREIGN KEY (series_id) REFERENCES document_series (id)');
        $this->addSql('ALTER TABLE document ADD CONSTRAINT fk_document_predecessor FOREIGN KEY (predecessor_id) REFERENCES document (id)');
        $this->addSql('ALTER TABLE document_custody ADD CONSTRAINT fk_document_custody_document FOREIGN KEY (document_id) REFERENCES document (id)');
        $this->addSql('ALTER TABLE bank_account_evidence ADD CONSTRAINT fk_bank_account_evidence_document FOREIGN KEY (document_id) REFERENCES document (id)');
    }

    /** Whether there are rows and not exactly one organization to give them to. */
    private function holdsRowsWithoutOneOwner(): bool
    {
        return true === $this->connection->fetchOne(
            'SELECT (EXISTS (SELECT 1 FROM document_series) OR EXISTS (SELECT 1 FROM document) '
            . 'OR EXISTS (SELECT 1 FROM document_custody) OR EXISTS (SELECT 1 FROM upload_intent)) '
            . 'AND (SELECT COUNT(*) <> 1 FROM organization)',
        );
    }
}

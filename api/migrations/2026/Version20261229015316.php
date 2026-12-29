<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * Gives the documents, their series, their custody rows and the upload intents to the only organization there is, and
 * holds each table to the organization of the connection.
 */
final class Version20261229015316 extends AbstractMigration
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
            $this->holds(
                'SELECT EXISTS (SELECT 1 FROM document_series) OR EXISTS (SELECT 1 FROM document) '
                . 'OR EXISTS (SELECT 1 FROM document_custody) OR EXISTS (SELECT 1 FROM upload_intent)',
            )
                && !$this->holds('SELECT COUNT(*) = 1 FROM organization'),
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
        $this->addSql('CREATE INDEX idx_document_custody_organization_id ON document_custody (organization_id)');
        $this->addSql('CREATE INDEX idx_document_series_organization_id ON document_series (organization_id)');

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
            $this->holds(
                'SELECT COUNT(DISTINCT organization_id) > 1 FROM ('
                . 'SELECT organization_id FROM document_series '
                . 'UNION ALL SELECT organization_id FROM upload_intent'
                . ') owners',
            ),
            'The documents, or the uploads in flight, belong to more than one organization, and the previous version shows every document to everybody.',
        );

        foreach (self::TABLES as $table) {
            $this->addSql(\sprintf('DROP POLICY %1$s_organization ON %1$s', $table));
            $this->addSql(\sprintf('ALTER TABLE %s NO FORCE ROW LEVEL SECURITY', $table));
            $this->addSql(\sprintf('ALTER TABLE %s DISABLE ROW LEVEL SECURITY', $table));
        }

        $this->addSql('DROP INDEX uniq_document_organization_idempotency_key_hash');
        $this->addSql('DROP INDEX idx_document_organization_created_at_id');
        $this->addSql('DROP INDEX uniq_upload_intent_organization_key_hash');
        $this->addSql('DROP INDEX idx_document_custody_organization_id');
        $this->addSql('DROP INDEX idx_document_series_organization_id');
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
    }

    private function holds(string $question): bool
    {
        return true === $this->connection->fetchOne($question);
    }
}

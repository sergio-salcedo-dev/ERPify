<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * Gives each image the organization it belongs to, and holds the table to it.
 *
 * A bank's logo has the bank's and a preview the document's. A person's avatar has none, because a person may work in
 * several organizations and has one face; and neither has an image nobody holds, which is only waiting for its release.
 *
 * So the policies differ from those of a table every row of which has an owner. The first writes a row of nobody only
 * from a connection that acts for nobody, and shows it to none. The second shows a row of nobody, and never one of an
 * organization, to a connection that has proven its id. It is `FOR SELECT`: it neither writes, deletes nor locks.
 *
 * What is compared on reading comes from `required_organization()`, which refuses a connection that names nobody. "No
 * preview is left of this document" is what a worker records before it stops looking, so it is not an answer to give
 * to one that could not see them.
 */
final class Version20261229053000 extends AbstractMigration
{
    #[Override]
    public function getDescription(): string
    {
        return 'Scope image to an organization, with the images of people belonging to none.';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(
            $this->holds(
                'SELECT EXISTS (SELECT 1 FROM image i WHERE i.origin_id IS NOT NULL '
                . 'AND NOT EXISTS (SELECT 1 FROM document d WHERE d.id = i.origin_id)) '
                . 'AND (SELECT COUNT(*) <> 1 FROM organization)',
            ),
            'There are previews of documents that do not exist, and whose they are can only be told when there is '
            . 'exactly one organization. Start the previous image and its workers, let the orphan sweep finish, and '
            . 'deploy again.',
        );

        $this->addSql('ALTER TABLE image ADD organization_id UUID');
        $this->addSql('UPDATE image SET organization_id = bank.organization_id FROM bank WHERE bank.logo_image_id = image.id');
        $this->addSql('UPDATE image SET organization_id = document.organization_id FROM document WHERE document.id = image.origin_id');
        $this->addSql('UPDATE image SET organization_id = (SELECT id FROM organization) WHERE origin_id IS NOT NULL AND organization_id IS NULL');
        $this->addSql('ALTER TABLE image ADD CONSTRAINT fk_image_organization FOREIGN KEY (organization_id) REFERENCES organization (id)');
        $this->addSql('ALTER TABLE image ADD CONSTRAINT image_derivative_has_organization CHECK (origin_id IS NULL OR organization_id IS NOT NULL)');
        $this->addSql('DROP INDEX uniq_image_origin_part');
        $this->addSql('CREATE UNIQUE INDEX uniq_image_organization_origin_part ON image (organization_id, origin_type, origin_id, origin_part) WHERE (origin_part IS NOT NULL)');
        $this->addSql('CREATE INDEX idx_image_organization_origin ON image (organization_id, origin_type, origin_id)');

        $this->addSql('ALTER TABLE image ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE image FORCE ROW LEVEL SECURITY');
        // Each subquery is evaluated once per statement; the bare call would be once per row.
        $this->addSql(
            'CREATE POLICY image_organization ON image '
            . 'USING (organization_id = (SELECT required_organization())) '
            . 'WITH CHECK (organization_id IS NOT DISTINCT FROM (SELECT current_organization()))',
        );
        $this->addSql(
            'CREATE POLICY image_proven_key ON image FOR SELECT '
            . 'USING (organization_id IS NULL AND id = (SELECT proven_key()))',
        );
    }

    #[Override]
    public function down(Schema $schema): void
    {
        $this->abortIf(
            $this->holds('SELECT EXISTS (SELECT 1 FROM image) AND (SELECT COUNT(*) > 1 FROM organization)'),
            'With more than one organization the previous version shows every image to whoever has its id.',
        );

        $this->addSql('DROP POLICY image_proven_key ON image');
        $this->addSql('DROP POLICY image_organization ON image');
        $this->addSql('ALTER TABLE image NO FORCE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE image DISABLE ROW LEVEL SECURITY');
        $this->addSql('DROP INDEX idx_image_organization_origin');
        $this->addSql('DROP INDEX uniq_image_organization_origin_part');
        $this->addSql('ALTER TABLE image DROP CONSTRAINT image_derivative_has_organization');
        $this->addSql('ALTER TABLE image DROP CONSTRAINT fk_image_organization');
        $this->addSql('ALTER TABLE image DROP organization_id');
        $this->addSql('CREATE UNIQUE INDEX uniq_image_origin_part ON image (origin_type, origin_id, origin_part) WHERE (origin_part IS NOT NULL)');
    }

    private function holds(string $question): bool
    {
        return true === $this->connection->fetchOne($question);
    }
}

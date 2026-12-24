<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224072407 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Documents previews: the part of its origin a dependent image renders, one derivative per part.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE image ADD origin_part INT DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_image_origin_part ON image (origin_type, origin_id, origin_part) WHERE (origin_part IS NOT NULL)');
        // A part belongs to an origin and counts from one: a part on a fungible image would be reached by no owner.
        $this->addSql('ALTER TABLE image ADD CONSTRAINT chk_image_origin_part CHECK (origin_part IS NULL OR (origin_id IS NOT NULL AND origin_part >= 1))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE image DROP CONSTRAINT chk_image_origin_part');
        $this->addSql('DROP INDEX uniq_image_origin_part');
        $this->addSql('ALTER TABLE image DROP origin_part');
    }
}

<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224134108 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Iam preferences: one row per person holding the appearance they chose.';
    }

    public function up(Schema $schema): void
    {
        // No foreign key to identity_user: the row is removed by the erasure use case that owns it, never by a cascade.
        $this->addSql('CREATE TABLE iam_user_preferences (user_id UUID NOT NULL, theme VARCHAR(16) NOT NULL, id UUID NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_iam_user_preferences_user_id ON iam_user_preferences (user_id)');
        // The set the domain's Theme enum holds: a theme added there needs a migration widening this.
        $this->addSql("ALTER TABLE iam_user_preferences ADD CONSTRAINT chk_iam_user_preferences_theme CHECK (theme IN ('light', 'dark', 'system'))");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE iam_user_preferences');
    }
}

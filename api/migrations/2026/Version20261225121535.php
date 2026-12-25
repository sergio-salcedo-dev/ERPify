<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225121535 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Iam preferences: the language a person chose, and a theme that may stay unchosen beside it.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE iam_user_preferences ADD language VARCHAR(2) DEFAULT NULL');
        // A row created by choosing a language holds no theme: "never chose" must not read as a stored default.
        $this->addSql('ALTER TABLE iam_user_preferences ALTER theme DROP NOT NULL');
        // The set the domain's Language enum holds: a language added there needs a migration widening this.
        $this->addSql("ALTER TABLE iam_user_preferences ADD CONSTRAINT chk_iam_user_preferences_language CHECK (language IN ('en', 'es'))");
    }

    public function down(Schema $schema): void
    {
        // The older shape cannot say "theme never chosen". A row that says so holds nothing else once the language
        // is gone, and there a person who never chose is one without a row.
        $this->addSql('DELETE FROM iam_user_preferences WHERE theme IS NULL');
        $this->addSql('ALTER TABLE iam_user_preferences ALTER theme SET NOT NULL');
        $this->addSql('ALTER TABLE iam_user_preferences DROP language');
    }
}

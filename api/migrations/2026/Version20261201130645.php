<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * User avatar: the opaque id of the image a user holds. Nullable with no default (a user without an avatar is the
 * normal case) and no foreign key into `image` — the aggregate references it by id only, and the release of the
 * image is a queued request, never a cascade.
 */
final class Version20261201130645 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add identity_user.avatar_image_id (the id of the avatar a user holds).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE identity_user ADD avatar_image_id UUID DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE identity_user DROP avatar_image_id');
    }
}

<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * Data only: removes the memberships of identities whose invitation was revoked before anybody accepted it.
 *
 * `REVOKED` is reached only from `INVITED` and nothing leaves it, so no row selected here can belong to somebody who
 * is, or can still become, a member.
 *
 * `down()` gives every withdrawn identity a membership again, which is the state the code it returns to writes and
 * expects. The organization comes from the invitation that granted it. The row's own id is not recoverable, and
 * its instant is the identity's creation, which the invitation wrote in the same transaction as the membership. An
 * identity erased since is absent from `identity_user`, so no erased person's id comes back.
 */
final class Version20261225223000 extends AbstractMigration
{
    #[Override]
    public function getDescription(): string
    {
        return 'Remove the memberships of people whose invitation was revoked before they accepted it.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            DELETE FROM membership m
            USING identity_user u
            WHERE u.id = m.user_id
              AND u.status = 'REVOKED'
            SQL);
    }

    #[Override]
    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            INSERT INTO membership (id, user_id, organization_id, created_at, updated_at)
            SELECT DISTINCT ON (u.id) uuidv7(), u.id, i.organization_id, u.created_at, u.created_at
            FROM identity_user u
            JOIN iam_invitation i ON i.invited_user_id = u.id
            WHERE u.status = 'REVOKED'
            ORDER BY u.id, i.id
            ON CONFLICT (user_id) DO NOTHING
            SQL);
    }
}

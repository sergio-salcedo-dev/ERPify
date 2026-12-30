<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * Gives every retired account back to its person. An account is nobody's to retire: an organization says who works in
 * it, and that is a suspension of the membership.
 *
 * Whoever retired one meant that the person was not to work there, so each of their active memberships is suspended
 * first, and an administrator lifts it or removes them. One who belongs to nothing still cannot sign in, and can be
 * invited.
 *
 * The table of the accounts is locked before anything is read of it. Otherwise somebody the previous release retired
 * between the first statement and the second would be put in service with no suspension. It also keeps the order everybody
 * else takes, the identity before the membership.
 *
 * The constraint is for the previous release, which may still be serving: it would write the status this one cannot
 * read. Its administrators get an error instead.
 *
 * Nothing is told: the trail and the event store keep that each was retired and when. `down()` leaves everybody as they
 * are, since which suspensions came from here is not written anywhere, and the previous release reads both states.
 *
 * It needs a role no policy filters. For any other the suspension would match no row and report nothing, and everybody
 * retired would be let in.
 */
final class Version20261230051300 extends AbstractMigration
{
    #[Override]
    public function getDescription(): string
    {
        return 'Suspend the membership of everybody whose account was retired, and put the account back in service.';
    }

    #[Override]
    public function up(Schema $schema): void
    {
        $this->abortIf(
            true !== $this->connection->fetchOne(
                'SELECT rolsuper OR rolbypassrls FROM pg_roles WHERE rolname = current_user',
            ),
            'The policies of the tables filter this role, so it would suspend nobody and then let in everybody whose '
            . 'account was retired. Run the migrations as the owner the deployment declares, who is a superuser or has '
            . 'BYPASSRLS.',
        );

        $this->addSql('LOCK TABLE identity_user');
        $this->addSql(<<<'SQL'
            UPDATE membership m
            SET status = 'SUSPENDED'
            FROM identity_user u
            WHERE u.id = m.user_id AND u.status = 'DEACTIVATED' AND m.status = 'ACTIVE'
            SQL);
        $this->addSql("UPDATE identity_user SET status = 'ACTIVE' WHERE status = 'DEACTIVATED'");
        $this->addSql(
            "ALTER TABLE identity_user ADD CONSTRAINT identity_user_nobody_is_retired CHECK (status <> 'DEACTIVATED')",
        );
    }

    #[Override]
    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE identity_user DROP CONSTRAINT identity_user_nobody_is_retired');
    }
}

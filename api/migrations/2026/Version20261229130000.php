<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * Lets a person be a member of several organizations, and of each one once.
 *
 * The new index leads with the person, so it also serves the reads that ask for every membership of one.
 *
 * A session says whether the person has still to choose where to work. The default is what an image that never asks
 * writes, and it asks nobody.
 *
 * `down()` refuses while somebody has several memberships: the previous version works for one organization and would
 * have to pick which of them a person loses. It asks as a role no policy filters, since any other would find nobody.
 */
final class Version20261229130000 extends AbstractMigration
{
    #[Override]
    public function getDescription(): string
    {
        return 'Allow a person one membership in each organization, and record the choice a session owes.';
    }

    #[Override]
    public function up(Schema $schema): void
    {
        $this->addSql('DROP INDEX uniq_86ffd285a76ed395');
        $this->addSql(
            'CREATE UNIQUE INDEX uniq_membership_user_id_organization_id ON membership (user_id, organization_id)',
        );
        $this->addSql('ALTER TABLE iam_session ADD choice_owed BOOLEAN DEFAULT false NOT NULL');
    }

    #[Override]
    public function down(Schema $schema): void
    {
        $this->abortIf(
            true !== $this->connection->fetchOne(
                'SELECT rolsuper OR rolbypassrls FROM pg_roles WHERE rolname = current_user',
            ),
            'The policies of the table filter this role, so it cannot tell whether somebody has several memberships. '
            . 'Run the migrations as the owner the deployment declares, who is a superuser or has BYPASSRLS.',
        );

        $ofSeveral = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM (SELECT 1 FROM membership GROUP BY user_id HAVING COUNT(*) > 1) AS several',
        );
        $this->abortIf(
            0 !== $ofSeveral,
            \sprintf(
                '%s person(s) belong to several organizations and the previous version keeps one membership each. '
                . 'End the others first.',
                \is_int($ofSeveral) ? $ofSeveral : 'An unknown number of',
            ),
        );

        $this->addSql('ALTER TABLE iam_session DROP choice_owed');
        $this->addSql('DROP INDEX uniq_membership_user_id_organization_id');
        $this->addSql('CREATE UNIQUE INDEX uniq_86ffd285a76ed395 ON membership (user_id)');
    }
}

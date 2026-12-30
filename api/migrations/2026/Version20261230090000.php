<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * Stops a release that does not know the policies of `event_store` from advancing a projection while the installation
 * holds more than one organization. Such a release sees part of the log, and a checkpoint moved past what it did not
 * see loses those events to every later run.
 *
 * It tells one by the setting `app.projected_events`, which every release that names the events it projects keeps on
 * its session before each statement, and which no earlier one ever set. It is a guard against an accident and not a
 * boundary: any session can set it.
 *
 * The condition is the trigger's own, so the function is not called at all for a session that has the setting, nor
 * for a checkpoint that goes back to be rebuilt.
 */
final class Version20261230090000 extends AbstractMigration
{
    #[Override]
    public function getDescription(): string
    {
        return 'Refuse to advance a projection for a release that sees part of the event log, over several organizations.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE FUNCTION refuse_checkpoint_of_an_older_release() RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            BEGIN
                IF (SELECT COUNT(*) > 1 FROM (SELECT 1 FROM organization LIMIT 2) organizations) THEN
                    RAISE object_not_in_prerequisite_state USING
                        MESSAGE = 'this release may not run over more than one organization: it would lose events',
                        HINT = 'Deploy the current release again. See docs/deployment-guide.md, Rollback.';
                END IF;

                RETURN NEW;
            END
            $$
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TRIGGER projection_checkpoint_of_this_release BEFORE UPDATE ON projection_checkpoint
            FOR EACH ROW
            WHEN (NEW.last_sequence > OLD.last_sequence AND current_setting('app.projected_events', true) IS NULL)
            EXECUTE FUNCTION refuse_checkpoint_of_an_older_release()
            SQL);
    }

    #[Override]
    public function down(Schema $schema): void
    {
        $organizations = $this->connection->fetchOne('SELECT COUNT(*) FROM organization');
        $this->abortIf(
            \is_numeric($organizations) && (int) $organizations > 1,
            'This installation holds more than one organization, and no earlier release may run over them. Nothing was '
            . 'changed. Go forward with a fix instead: docs/deployment-guide.md, Rollback.',
        );

        $this->addSql('DROP TRIGGER projection_checkpoint_of_this_release ON projection_checkpoint');
        $this->addSql('DROP FUNCTION refuse_checkpoint_of_an_older_release()');
    }
}

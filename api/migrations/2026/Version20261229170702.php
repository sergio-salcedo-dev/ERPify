<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * What a security notice needs so as not to be missed: which lockouts and second-step locks were told, each by its
 * ordinal, how many an alert to administrators stands for and when the latest was, and when an operator last heard that
 * one is overdue.
 *
 * Every lockout before this one counts as told to its owner, except the one of a lock still in force that no notice
 * followed: its owner would be mailed about something long over. The instant of the latest is known only while its
 * expiry stands; for one already lifted whose alert waits, the alert gives the instant it leaves the wait.
 *
 * `identity_owed_administrator_alert.last_occurred_at` is nullable so that the previous version, which does not name it,
 * can still write a row.
 */
final class Version20261229170702 extends AbstractMigration
{
    #[Override]
    public function getDescription(): string
    {
        return 'Remember which lockouts were told, how many an alert stands for and when an overdue one was reported.';
    }

    #[Override]
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE identity_owed_administrator_alert ADD occurrences INT DEFAULT 1 NOT NULL');
        $this->addSql('ALTER TABLE identity_owed_administrator_alert ADD last_occurred_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE identity_owed_administrator_alert ADD overdue_reported_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE identity_totp_factor ADD second_step_lock_seq INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE identity_user ADD lockout_notified_seq INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE identity_user ADD last_lockout_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE identity_user ADD lockout_alert_run INT DEFAULT 0 NOT NULL');
        $this->addSql(<<<'SQL'
            UPDATE identity_user
            SET last_lockout_at = locked_until - INTERVAL '15 minutes',
                lockout_notified_seq = CASE
                    WHEN status = 'ACTIVE'
                        AND locked_until > (NOW() AT TIME ZONE 'UTC')
                        AND (lockout_notified_at IS NULL OR lockout_notified_at < locked_until - INTERVAL '15 minutes')
                    THEN lockout_seq - 1
                    ELSE lockout_seq
                END
            WHERE lockout_seq > 0
            SQL);
    }

    #[Override]
    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE identity_owed_administrator_alert DROP occurrences');
        $this->addSql('ALTER TABLE identity_owed_administrator_alert DROP last_occurred_at');
        $this->addSql('ALTER TABLE identity_owed_administrator_alert DROP overdue_reported_at');
        $this->addSql('ALTER TABLE identity_totp_factor DROP second_step_lock_seq');
        $this->addSql('ALTER TABLE identity_user DROP lockout_notified_seq');
        $this->addSql('ALTER TABLE identity_user DROP last_lockout_at');
        $this->addSql('ALTER TABLE identity_user DROP lockout_alert_run');
    }
}

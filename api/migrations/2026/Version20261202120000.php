<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The alerts the other administrators are owed, as rows, and the sign-in lockout counted by ordinal rather than by a
 * stored second.
 *
 * `identity_owed_administrator_alert` holds one row per owed alert: a second step that locked, or an administrator's
 * factor reset. `user_id` names the identity the alert is about, with no foreign key, like every person reference in
 * this schema; the identity erasure deletes it. A second-step lock still untold when this runs — in force and
 * unstamped, or lifted by a recovery code before its notice — is owed its row here, because until now the factor's
 * single stamp also stood for the administrators and the refusal that locked wrote nothing of its own.
 *
 * On `identity_user`, `privileged_lockout_seq` counts the lockouts tripped while the identity held `ADMIN` and
 * `privileged_lockout_reported_seq` the last one an alert reported; they replace the one-second instants
 * `privileged_lockout_at` / `privileged_lockout_reported_at`. A lockout the instants owed (none reported, or one
 * reported earlier) becomes ordinal 1 against 0; one they read as reported becomes 1 against 1. `down()` restores the
 * instants at the migration's own second, the same instant on both sides when the lockout was reported, so what was
 * owed stays owed; the instants themselves are not recoverable.
 */
final class Version20261202120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create identity_owed_administrator_alert and count privileged lockouts by ordinal on identity_user.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            'CREATE TABLE identity_owed_administrator_alert (id UUID NOT NULL, user_id UUID NOT NULL, '
            . 'kind VARCHAR(32) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, '
            . 'attempts INT DEFAULT 0 NOT NULL, next_attempt_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, '
            . 'PRIMARY KEY (id))',
        );
        $this->addSql(
            'CREATE INDEX idx_identity_owed_administrator_alert_user_id ON identity_owed_administrator_alert (user_id)',
        );
        $this->addSql(
            'CREATE INDEX idx_identity_owed_administrator_alert_due '
            . 'ON identity_owed_administrator_alert (next_attempt_at, id)',
        );
        $this->addSql(
            'INSERT INTO identity_owed_administrator_alert (id, user_id, kind, created_at, attempts, next_attempt_at) '
            . "SELECT uuidv7(), user_id, 'second-step-lock', LOCALTIMESTAMP(0), 0, LOCALTIMESTAMP(0) "
            . 'FROM identity_totp_factor '
            . 'WHERE (second_step_locked_at IS NOT NULL AND second_step_lock_notified_at IS NULL) '
            . 'OR lifted_lock_untold_at IS NOT NULL',
        );

        $this->addSql('ALTER TABLE identity_user ADD privileged_lockout_seq INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE identity_user ADD privileged_lockout_reported_seq INT DEFAULT 0 NOT NULL');
        $this->addSql(
            'UPDATE identity_user SET privileged_lockout_seq = 1, '
            . 'privileged_lockout_reported_seq = CASE WHEN privileged_lockout_reported_at >= privileged_lockout_at '
            . 'THEN 1 ELSE 0 END '
            . 'WHERE privileged_lockout_at IS NOT NULL',
        );
        $this->addSql('ALTER TABLE identity_user DROP COLUMN privileged_lockout_at');
        $this->addSql('ALTER TABLE identity_user DROP COLUMN privileged_lockout_reported_at');
    }

    public function down(Schema $schema): void
    {
        $this->addSql(
            'ALTER TABLE identity_user ADD privileged_lockout_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL',
        );
        $this->addSql(
            'ALTER TABLE identity_user ADD privileged_lockout_reported_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL',
        );
        $this->addSql(
            'UPDATE identity_user SET privileged_lockout_at = LOCALTIMESTAMP(0), '
            . 'privileged_lockout_reported_at = CASE '
            . 'WHEN privileged_lockout_reported_seq >= privileged_lockout_seq THEN LOCALTIMESTAMP(0) END '
            . 'WHERE privileged_lockout_seq > 0',
        );
        $this->addSql('ALTER TABLE identity_user DROP COLUMN privileged_lockout_reported_seq');
        $this->addSql('ALTER TABLE identity_user DROP COLUMN privileged_lockout_seq');
        $this->addSql('DROP TABLE identity_owed_administrator_alert');
    }
}

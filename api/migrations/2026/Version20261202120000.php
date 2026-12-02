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
 *
 * **What `down()` cannot carry back.** The old schema had one stamp on the factor for the owner and the administrators
 * together, so a lock still owed to the administrators is handed back by clearing that stamp on the factor of every
 * identity with an owed `second-step-lock` row: the old sweep then tells both audiences, and an owner already told is
 * told twice — a duplicate rather than a lost alert, the direction `PRODUCTION_SECURITY_CHECKLIST.md` §7 accepts. A
 * lock a recovery code lifted and whose owner was already told has no such stamp left to clear, and a `factor-reset`
 * obligation has no old-schema form at all: the old code alerted after the reset's commit and kept nothing. Both are
 * lost on rollback.
 *
 * Instants are taken in UTC — `(NOW() AT TIME ZONE 'UTC')::timestamp(0)` — because every timestamp column here holds
 * UTC wall-clock time and `LOCALTIMESTAMP` would follow the session's time zone.
 */
final class Version20261202120000 extends AbstractMigration
{
    private const string NOW_UTC = "(NOW() AT TIME ZONE 'UTC')::timestamp(0)";

    public function getDescription(): string
    {
        return 'Create identity_owed_administrator_alert and count privileged lockouts by ordinal on identity_user.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            'CREATE TABLE IF NOT EXISTS identity_owed_administrator_alert (id UUID NOT NULL, user_id UUID NOT NULL, '
            . 'kind VARCHAR(32) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, '
            . 'attempts INT DEFAULT 0 NOT NULL, next_attempt_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, '
            . 'PRIMARY KEY (id))',
        );
        $this->addSql(
            'CREATE INDEX IF NOT EXISTS idx_identity_owed_administrator_alert_user_id '
            . 'ON identity_owed_administrator_alert (user_id)',
        );
        $this->addSql(
            'CREATE INDEX IF NOT EXISTS idx_identity_owed_administrator_alert_due '
            . 'ON identity_owed_administrator_alert (next_attempt_at, id)',
        );
        $this->addSql(
            'INSERT INTO identity_owed_administrator_alert (id, user_id, kind, created_at, attempts, next_attempt_at) '
            . "SELECT uuidv7(), user_id, 'second-step-lock', " . self::NOW_UTC . ', 0, ' . self::NOW_UTC . ' '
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
        $this->addSql('ALTER TABLE identity_user DROP COLUMN IF EXISTS privileged_lockout_at');
        $this->addSql('ALTER TABLE identity_user DROP COLUMN IF EXISTS privileged_lockout_reported_at');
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
            'UPDATE identity_user SET privileged_lockout_at = ' . self::NOW_UTC . ', '
            . 'privileged_lockout_reported_at = CASE '
            . 'WHEN privileged_lockout_reported_seq >= privileged_lockout_seq THEN ' . self::NOW_UTC . ' END '
            . 'WHERE privileged_lockout_seq > 0',
        );
        $this->addSql('ALTER TABLE identity_user DROP COLUMN IF EXISTS privileged_lockout_reported_seq');
        $this->addSql('ALTER TABLE identity_user DROP COLUMN IF EXISTS privileged_lockout_seq');
        $this->addSql(
            'UPDATE identity_totp_factor SET second_step_lock_notified_at = NULL '
            . 'WHERE user_id IN (SELECT user_id FROM identity_owed_administrator_alert '
            . "WHERE kind = 'second-step-lock')",
        );
        $this->addSql('DROP TABLE IF EXISTS identity_owed_administrator_alert');
    }
}

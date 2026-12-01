<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The state the notices about a locked privileged identity are owed from, kept on the row that owns each obligation.
 *
 * On `identity_user`: `privileged_lockout_at`, the instant a sign-in lockout last tripped while the identity held
 * `ADMIN`; `privileged_lockout_reported_at`, the lockout the last administrators' alert reported; and
 * `privileged_lockout_alerted_at`, when that alert left — the start of its once-a-day window. On
 * `identity_totp_factor`: `lifted_lock_untold_at`, the instant of a second-step lock a recovery code lifted before its
 * notice went out.
 *
 * All four are nullable with no default: an existing row reads "nothing owed", and an `INSERT` from code that does not
 * name them — the previous image after a rollback — still succeeds. None names a person; all go with their row.
 */
final class Version20261201120000 extends AbstractMigration
{
    private const string TIMESTAMP = ' TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL';

    public function getDescription(): string
    {
        return 'Add the privileged-lockout alert state to identity_user and the lifted lock notice to '
            . 'identity_totp_factor.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE identity_user ADD COLUMN IF NOT EXISTS privileged_lockout_at' . self::TIMESTAMP);
        $this->addSql(
            'ALTER TABLE identity_user ADD COLUMN IF NOT EXISTS privileged_lockout_reported_at' . self::TIMESTAMP,
        );
        $this->addSql(
            'ALTER TABLE identity_user ADD COLUMN IF NOT EXISTS privileged_lockout_alerted_at' . self::TIMESTAMP,
        );
        $this->addSql(
            'ALTER TABLE identity_totp_factor ADD COLUMN IF NOT EXISTS lifted_lock_untold_at' . self::TIMESTAMP,
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE identity_totp_factor DROP COLUMN IF EXISTS lifted_lock_untold_at');
        $this->addSql('ALTER TABLE identity_user DROP COLUMN IF EXISTS privileged_lockout_alerted_at');
        $this->addSql('ALTER TABLE identity_user DROP COLUMN IF EXISTS privileged_lockout_reported_at');
        $this->addSql('ALTER TABLE identity_user DROP COLUMN IF EXISTS privileged_lockout_at');
    }
}

<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Makes the notices about a locked privileged identity survive the lift of its lock.
 *
 * On `identity_user`, `privileged_lockout_at` is the instant a sign-in lockout last tripped while the identity held
 * `ADMIN`, written by the failing attempt in the row write the lock already takes, and
 * `privileged_lockout_alerted_at` is when the other active administrators were last alerted about it — the
 * once-a-day window. On `identity_totp_factor`, `lifted_lock_untold_at` keeps the instant of a second-step lock that a
 * recovery code lifted before its notice went out, so the lift no longer discharges it.
 *
 * All three are nullable with no default: an existing row reads "nothing owed", and an `INSERT` from code that does
 * not name them — the previous image after a rollback — still succeeds. None names a person; all go with their row.
 */
final class Version20261201120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the durable privileged-lockout alert to identity_user and the lifted lock notice to '
            . 'identity_totp_factor.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            'ALTER TABLE identity_user ADD privileged_lockout_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL',
        );
        $this->addSql(
            'ALTER TABLE identity_user ADD privileged_lockout_alerted_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL',
        );
        $this->addSql(
            'ALTER TABLE identity_totp_factor ADD lifted_lock_untold_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL',
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE identity_totp_factor DROP lifted_lock_untold_at');
        $this->addSql('ALTER TABLE identity_user DROP privileged_lockout_alerted_at');
        $this->addSql('ALTER TABLE identity_user DROP privileged_lockout_at');
    }
}

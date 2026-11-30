<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Adds the wall on guessing an ENABLED second factor's code to `identity_totp_factor`: `failed_code_attempts` counts
 * consecutive refused codes, `second_step_locked_at` is set by the tenth and refuses every code from then on,
 * `second_step_lock_notified_at` stamps the one notice its owner is owed per lock, and
 * `cleared_failures_pending_notice` holds how many consecutive refusals an accepted code cleared until the owner is
 * told. None of them names a person; all go with the row.
 *
 * The two counts keep a DEFAULT of zero, declared on the mapping too: existing rows read zero, and a row written by
 * anything but the aggregate — a seed, a test fixture inserting the columns it knows — still satisfies NOT NULL.
 */
final class Version20261129120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the consecutive-refusal lock and its notices to identity_totp_factor.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE identity_totp_factor ADD failed_code_attempts INT DEFAULT 0 NOT NULL');
        $this->addSql(
            'ALTER TABLE identity_totp_factor ADD second_step_locked_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL',
        );
        $this->addSql(
            'ALTER TABLE identity_totp_factor '
            . 'ADD second_step_lock_notified_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL',
        );
        $this->addSql('ALTER TABLE identity_totp_factor ADD cleared_failures_pending_notice INT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE identity_totp_factor DROP cleared_failures_pending_notice');
        $this->addSql('ALTER TABLE identity_totp_factor DROP second_step_lock_notified_at');
        $this->addSql('ALTER TABLE identity_totp_factor DROP second_step_locked_at');
        $this->addSql('ALTER TABLE identity_totp_factor DROP failed_code_attempts');
    }
}

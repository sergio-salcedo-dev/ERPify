<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Adds the recovery codes of an enabled second factor to `identity_totp_factor` — `recovery_code_digests`, the
 * digests of the codes not yet spent (never a code in clear), and `recovery_codes_used_pending_notice`, how many were
 * spent since their owner was last told — and admits `credential-retired` as a reason on a `dek_keystore` tombstone,
 * the label of a factor's key destroyed by a disable or a reset rather than by an erasure.
 *
 * Both columns keep a DEFAULT, declared on the mapping too, so existing rows read "no codes, nothing owed" and a row
 * written by anything but the aggregate (a seed, a scenario inserting the columns it knows) still satisfies NOT
 * NULL. Neither names a person; both go with the row.
 *
 * `down()` relabels any `credential-retired` tombstone `erasure` before restoring the narrower check, since the
 * earlier schema has no word for it: the subject-erasure reconciler of that schema then reports each one, which is
 * the truthful reading of a tombstone it cannot explain.
 */
final class Version20261130120000 extends AbstractMigration
{
    private const string CHECK = 'dek_keystore_destroy_reason_check';

    public function getDescription(): string
    {
        return 'Add second-factor recovery codes to identity_totp_factor and the credential-retired destroy reason.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE identity_totp_factor ADD recovery_code_digests JSON DEFAULT '[]' NOT NULL");
        $this->addSql(
            'ALTER TABLE identity_totp_factor ADD recovery_codes_used_pending_notice INT DEFAULT 0 NOT NULL',
        );

        $this->addSql('ALTER TABLE dek_keystore DROP CONSTRAINT IF EXISTS ' . self::CHECK);
        $this->addSql($this->addCheck("'aborted-upload', 'credential-retired', 'erasure'"));
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE dek_keystore DROP CONSTRAINT IF EXISTS ' . self::CHECK);
        $this->addSql("UPDATE dek_keystore SET destroy_reason = 'erasure' WHERE destroy_reason = 'credential-retired'");
        $this->addSql($this->addCheck("'aborted-upload', 'erasure'"));

        $this->addSql('ALTER TABLE identity_totp_factor DROP recovery_codes_used_pending_notice');
        $this->addSql('ALTER TABLE identity_totp_factor DROP recovery_code_digests');
    }

    private function addCheck(string $reasons): string
    {
        return 'ALTER TABLE dek_keystore ADD CONSTRAINT ' . self::CHECK . ' CHECK ('
            . '(destroyed_at IS NULL AND destroy_reason IS NULL) '
            . 'OR (destroyed_at IS NOT NULL AND destroy_reason IS NOT NULL '
            . 'AND destroy_reason IN (' . $reasons . ')))';
    }
}

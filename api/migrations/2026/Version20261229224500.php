<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Override;

/**
 * A re-sweep may be of one organization: somebody who left it and keeps their account is swept in its rows alone.
 *
 * `NULLS NOT DISTINCT` is what keeps one row for each erased account, whose re-sweep names no organization.
 *
 * `down()` refuses while such a re-sweep waits: the previous version reads every row as an erased account and would
 * forget it on finding the person alive, with the rows it was owed still naming them. It ends with the first
 * tick that works once its hour is over, so one that fails on every tick has to be repaired first.
 */
final class Version20261229224500 extends AbstractMigration
{
    #[Override]
    public function getDescription(): string
    {
        return 'Let the re-sweep of an erased person be of one organization.';
    }

    #[Override]
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE identity_erasure_resweep ADD organization_id UUID DEFAULT NULL');
        $this->addSql('DROP INDEX uniq_identity_erasure_resweep_subject_id');
        $this->addSql(
            'CREATE UNIQUE INDEX uniq_identity_erasure_resweep_subject_organization '
            . 'ON identity_erasure_resweep (subject_id, organization_id) NULLS NOT DISTINCT',
        );
    }

    #[Override]
    public function down(Schema $schema): void
    {
        $this->abortIf(
            0 !== $this->connection->fetchOne(
                'SELECT COUNT(*) FROM identity_erasure_resweep WHERE organization_id IS NOT NULL',
            ),
            'Somebody left an organization and its rows are still being swept, for an hour. Let the scheduler '
            . 'forget them; if one is older, its sweep is failing and the log of the scheduler says why.',
        );

        $this->addSql('DROP INDEX uniq_identity_erasure_resweep_subject_organization');
        $this->addSql('ALTER TABLE identity_erasure_resweep DROP organization_id');
        $this->addSql(
            'CREATE UNIQUE INDEX uniq_identity_erasure_resweep_subject_id ON identity_erasure_resweep (subject_id)',
        );
    }
}

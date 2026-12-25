<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225085431 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'audit_log: correlation_id becomes nullable and is cleared on the rows an erasure anonymised or left as its evidence.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE audit_log ALTER correlation_id DROP NOT NULL');
        // A row anonymised under the NOT NULL column still joins to the logs of its request, and no erasure pass
        // matches it again. The two actions are the ones AuditErasureEvidence::ACTIONS holds: their rows carry the
        // pseudonym. Rows are locked in id order, the order every other writer of this table takes them in.
        $this->addSql("UPDATE audit_log SET correlation_id = NULL WHERE id IN (SELECT id FROM audit_log WHERE correlation_id IS NOT NULL AND (actor_erased OR resource_erased OR action IN ('GDPR_ERASURE_EXECUTED', 'GDPR_SUBJECT_ERASED')) ORDER BY id FOR UPDATE)");
    }

    public function down(Schema $schema): void
    {
        // The cleared ids are gone by design. The row's own id satisfies NOT NULL, is unique, and joins to no log.
        $this->addSql('UPDATE audit_log SET correlation_id = id WHERE correlation_id IS NULL');
        $this->addSql('ALTER TABLE audit_log ALTER correlation_id SET NOT NULL');
    }
}

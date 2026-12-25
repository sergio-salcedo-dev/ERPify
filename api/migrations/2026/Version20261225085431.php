<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225085431 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Clears the correlation id of the audit_log and event_store rows an erasure leaves uncorrelated; audit_log.correlation_id becomes nullable.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE audit_log ALTER correlation_id DROP NOT NULL');
        // A row anonymised under the NOT NULL column still joins to the logs of its request, and no erasure pass
        // matches it again. The two actions are the ones AuditErasureEvidence::ACTIONS holds. The ALTER above
        // already holds ACCESS EXCLUSIVE on audit_log until the commit, so every audit read and write waits for both
        // updates; the id order is the one every other writer of the table takes its rows in.
        $this->addSql("UPDATE audit_log SET correlation_id = NULL WHERE id IN (SELECT id FROM audit_log WHERE correlation_id IS NOT NULL AND (actor_erased OR resource_erased OR action IN ('GDPR_ERASURE_EXECUTED', 'GDPR_SUBJECT_ERASED')) ORDER BY id FOR UPDATE)");
        // The same for event_store: a row naming a pseudonym was rewritten by an erasure, whose evidence holds that
        // pseudonym and is never pruned. The release of an image names no person, and the request that asked for it
        // can hold one in its path. The order of the two tables is the erasure's own.
        $this->addSql("UPDATE event_store SET metadata = metadata - 'correlation_id' WHERE sequence IN (SELECT e.sequence FROM (SELECT DISTINCT CAST(metadata->>'anonymized_actor_id' AS UUID) AS id FROM audit_log WHERE action = 'GDPR_ERASURE_EXECUTED') pseudonym JOIN event_store e ON e.aggregate_id = pseudonym.id OR event_store_uuids(e.payload) @> ARRAY[pseudonym.id] OR event_store_uuids(e.metadata) @> ARRAY[pseudonym.id] WHERE jsonb_exists(e.metadata, 'correlation_id') UNION SELECT sequence FROM event_store WHERE event_name = 'erpify.shared.image.deletion_requested' AND jsonb_exists(metadata, 'correlation_id'))");
    }

    public function down(Schema $schema): void
    {
        // The cleared ids are gone by design, on both logs. The row's own id satisfies NOT NULL, is unique, and joins to no log.
        $this->addSql('UPDATE audit_log SET correlation_id = id WHERE correlation_id IS NULL');
        $this->addSql('ALTER TABLE audit_log ALTER correlation_id SET NOT NULL');
    }
}

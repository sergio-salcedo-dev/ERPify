<?php

declare(strict_types=1);

namespace Erpify\Shared\Audit\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Erpify\Shared\Audit\Application\AuditLogEntry;
use Erpify\Shared\Audit\Application\AuditLogWriter;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * {@link AuditLogWriter} on the append-only `audit_log` table via plain DBAL. The `id` is the v7 UUID the
 * entry minted, never a database value, so `ON CONFLICT DO NOTHING` makes a redelivery of the **same**
 * message a silent no-op — at-least-once delivery never writes a second row nor aborts the caller's
 * transaction. There is deliberately no `UPDATE`/`DELETE` path: the log is immutable here (retention and
 * GDPR erasure are a separate concern). A freshly inserted entry is erased on neither axis, so
 * `actor_erased` and `resource_erased` are both written as a constant `FALSE` here; only the two GDPR
 * erasures flip them, each its own ({@see DbalAuditActorAnonymiser}, {@see DbalAuditResourceAnonymiser}).
 *
 * `organization_id` is the organization the connection acts for, or `NULL` with none. The database supplies it, so the
 * stamp and the policy that judges it cannot disagree. Attributing a row to an organization therefore means writing it
 * while that organization is in context. No caller passes one.
 *
 * `ON CONFLICT` names no column. Naming one makes PostgreSQL ask the row being written to be readable too, and a row
 * of no organization never is: the insert would be refused. The primary key is the only unique constraint there is.
 *
 * It owns no transaction and does not swallow database failures — the best-effort boundary that keeps an
 * audit failure from sinking a use case lives in the caller.
 *
 * `metadata` is cast to an object before encoding so an entry carrying none stores `{}` rather than `[]`:
 * PHP's empty array encodes as a JSON array, which gives the column two shapes and only one of them is
 * deconstructable — `jsonb_each('[]')` raises, where `->>'key'` merely answers NULL. The cast is at the top
 * level only, so a list nested under a key (the role arrays in a roles-changed entry) stays a JSON array;
 * `JSON_FORCE_OBJECT` would rewrite those into `{"0": …}` and change what the trail records.
 */
#[AsAlias(AuditLogWriter::class)]
final readonly class DbalAuditLogWriter implements AuditLogWriter
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[Override]
    public function write(AuditLogEntry $entry): void
    {
        $this->connection->executeStatement(
            'INSERT INTO audit_log '
            . '(id, level, action, actor_type, actor_id, correlation_id, resource_type, resource_id, '
            . 'metadata, ip, user_agent, actor_erased, resource_erased, occurred_on, encryption_scope_id, '
            . 'organization_id) '
            . 'VALUES (CAST(:id AS UUID), :level, :action, :actor_type, CAST(:actor_id AS UUID), '
            . 'CAST(:correlation_id AS UUID), :resource_type, CAST(:resource_id AS UUID), '
            . 'CAST(:metadata AS JSONB), :ip, :user_agent, FALSE, FALSE, CAST(:occurred_on AS TIMESTAMPTZ), '
            . ':encryption_scope_id, current_organization()) '
            . 'ON CONFLICT DO NOTHING',
            [
                'id' => $entry->id,
                'level' => $entry->level->value,
                'action' => $entry->action,
                'actor_type' => $entry->provenance->actor->type->value,
                'actor_id' => $entry->provenance->actor->actorId,
                'correlation_id' => $entry->provenance->correlationId,
                'resource_type' => $entry->resource?->type,
                'resource_id' => $entry->resource?->id,
                'metadata' => \json_encode((object) $entry->metadata, JSON_THROW_ON_ERROR),
                'ip' => $entry->provenance->ip,
                'user_agent' => $entry->provenance->userAgent,
                'occurred_on' => $entry->provenance->occurredOn->format('Y-m-d H:i:s.uP'),
                'encryption_scope_id' => $entry->encryptionScopeId,
            ],
        );
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Backoffice\Audit\Infrastructure;

use Doctrine\DBAL\Connection;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Support\Database\OwnerConnection;

/**
 * Commits timeline rows under one correlation id and takes them back out. Committed, because an export reads on a
 * connection of its own, which sees nothing of an open transaction; under one correlation id, so a test filters by it
 * and never depends on, or empties, what other tests left in the table. They are the functional session's
 * organization's, and planted by the owner, so it does not matter who is in context.
 */
trait SeedsAuditTimelineRows
{
    private const string CORRELATION_ID = '0190c0de-0000-7000-8000-00000000e4b0';

    /** Rows one second apart, `ROW_1` the oldest. */
    private function seedRows(Connection $connection, int $count, int $from = 1): void
    {
        $owner = OwnerConnection::beside($connection);
        $owner->executeStatement(
            'INSERT INTO organization (id, name, created_at, updated_at) VALUES (?, ?, now(), now()) '
            . 'ON CONFLICT (id) DO NOTHING',
            [FixedTenantContext::ORGANIZATION_ID, 'Functional Audit'],
        );
        $owner->executeStatement(
            <<<'SQL'
                INSERT INTO audit_log (id, level, action, actor_type, actor_id, correlation_id, resource_type,
                    resource_id, metadata, actor_erased, resource_erased, occurred_on, organization_id)
                SELECT gen_random_uuid(), 'security', 'ROW_' || n, 'user', CAST(:actor AS UUID),
                    CAST(:correlation AS UUID), 'Bank', gen_random_uuid(), '{}', false, false,
                    TIMESTAMPTZ '2026-03-01 00:00:00+00' + n * INTERVAL '1 second', CAST(:organization AS UUID)
                FROM generate_series(CAST(:first AS INT), CAST(:last AS INT)) AS n
                SQL,
            [
                'actor' => '11111111-1111-7111-8111-111111111111',
                'correlation' => self::CORRELATION_ID,
                'organization' => FixedTenantContext::ORGANIZATION_ID,
                'first' => $from,
                'last' => $from + $count - 1,
            ],
        );
    }

    private function deleteSeededRows(Connection $connection): void
    {
        OwnerConnection::beside($connection)->executeStatement(
            'DELETE FROM audit_log WHERE correlation_id = CAST(:correlation AS UUID)',
            ['correlation' => self::CORRELATION_ID],
        );
    }
}

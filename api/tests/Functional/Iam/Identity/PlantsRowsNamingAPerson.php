<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Uuid\Domain\Uuid;
use Symfony\Component\Uid\Uuid as RandomUuid;

/**
 * One row naming a person in every table where an organization may name one, and what of them each organization keeps.
 *
 * The tables are read from the database, so one added later is asked too. Everything is planted and read as the role
 * that owns the database, since the application's own sees one organization at a time.
 */
trait PlantsRowsNamingAPerson
{
    /** The schedule of the re-sweep names on purpose who left, for one window. */
    private const string RESWEEPS = 'identity_erasure_resweep';

    abstract private function owner(): Connection;

    /** Every table that names somebody, or a row another test left would reach the reconcilers. */
    private function emptyPeople(): void
    {
        $this->owner()->executeStatement(
            'TRUNCATE iam_invitation, iam_session, membership, organization, identity_user, event_store, audit_log, '
            . 'identity_owed_administrator_alert, identity_erasure_resweep, identity_password_reset_token, '
            . 'identity_recovery_secret, identity_totp_factor, iam_user_preferences, document_series, '
            . 'upload_intent CASCADE',
        );
    }

    private function plantAccount(string $personId): void
    {
        $this->owner()->executeStatement(
            'INSERT INTO identity_user (id, email, password_hash, status, failed_attempts, created_at, updated_at) '
            . "VALUES (:id, :email, 'a-hash', 'ACTIVE', 0, NOW(), NOW())",
            ['id' => $personId, 'email' => $this->addressOf($personId)],
        );
    }

    /** Of the account and of no organization, so only the end of the account may take it. */
    private function plantSecondFactor(string $personId): void
    {
        $this->owner()->executeStatement(
            'INSERT INTO identity_totp_factor (id, user_id, scope_id, sealed_secret, enrolment_started_at, '
            . 'failed_confirm_attempts, enabled_at, created_at, updated_at) '
            . "VALUES (:id, :person, :scope, 'sealed', NOW(), 0, NOW(), NOW(), NOW())",
            ['id' => Uuid::generate(), 'person' => $personId, 'scope' => RandomUuid::v4()->toRfc4122()],
        );
    }

    private function plantRowsNaming(string $personId, string $organizationId): void
    {
        $this->plantInvitation($personId, $organizationId);
        $this->plantAuditRow($personId, $organizationId);
        $this->plantAuditResourceRow($personId, $organizationId);
        $this->plantEvent($personId, $organizationId);
        $this->plantDocument($personId, $organizationId);
        $this->owner()->executeStatement(
            'INSERT INTO identity_owed_administrator_alert '
            . '(id, user_id, kind, created_at, attempts, next_attempt_at, organization_id) '
            . "VALUES (:id, :person, 'second-factor-disabled', NOW(), 0, TIMESTAMP '2100-01-01', :organization)",
            $this->row($personId, $organizationId),
        );
    }

    /** One they accepted, which is the state that names them. */
    private function plantInvitation(string $personId, string $organizationId): void
    {
        $this->owner()->executeStatement(
            'INSERT INTO iam_invitation (id, organization_id, invited_user_id, token_hash, expires_at, status, '
            . 'created_at, updated_at) '
            . "VALUES (:id, :organization, :person, :hash, TIMESTAMP '2100-01-01', 'ACCEPTED', NOW(), NOW())",
            [...$this->row($personId, $organizationId), 'hash' => \hash('sha256', $personId . $organizationId)],
        );
    }

    /**
     * One to their address that waits for them, under an id that is nobody's.
     *
     * @return string the token its mail would carry
     */
    private function plantPendingInvitation(string $address, string $organizationId): string
    {
        $id = Uuid::generate();
        $secret = Uuid::generate();
        $this->owner()->executeStatement(
            'INSERT INTO iam_invitation (id, organization_id, invited_user_id, address, roles, token_hash, expires_at, '
            . 'status, created_at, updated_at) VALUES (:id, :organization, :nobody, :address, :roles, '
            . ":hash, TIMESTAMP '2100-01-01', 'SENT', NOW(), NOW())",
            [
                'id' => $id,
                'organization' => $organizationId,
                'nobody' => Uuid::generate(),
                'address' => $address,
                'roles' => \json_encode([Role::VIEWER->value], JSON_THROW_ON_ERROR),
                'hash' => \hash('sha256', $secret),
            ],
        );

        return $id . '.' . $secret;
    }

    /** @return list<mixed> the organizations with an invitation that waits for that address */
    private function organizationsWaitingFor(string $address): array
    {
        return $this->owner()->fetchFirstColumn(
            "SELECT organization_id FROM iam_invitation WHERE status = 'SENT' AND address = ? ORDER BY organization_id",
            [$address],
        );
    }

    private function addressOf(string $personId): string
    {
        return \substr($personId, -12) . '@erpify.test';
    }

    private function plantAuditRow(string $personId, string $organizationId): void
    {
        $this->owner()->executeStatement(
            'INSERT INTO audit_log (id, level, action, actor_type, actor_id, metadata, occurred_on, organization_id) '
            . "VALUES (:id, 'activity', 'PLANTED', 'user', :person, '{}', NOW(), :organization)",
            $this->row($personId, $organizationId),
        );
    }

    private function plantAuditResourceRow(string $personId, string $organizationId): void
    {
        $this->owner()->executeStatement(
            'INSERT INTO audit_log (id, level, action, actor_type, resource_type, resource_id, metadata, occurred_on, '
            . "organization_id) VALUES (:id, 'security', 'PLANTED', 'system', 'User', :person, '{}', NOW(), "
            . ':organization)',
            $this->row($personId, $organizationId),
        );
    }

    private function plantEvent(string $personId, string $organizationId): void
    {
        $this->owner()->executeStatement(
            'INSERT INTO event_store (event_id, aggregate_id, aggregate_type, aggregate_version, event_name, payload, '
            . 'metadata, tenant_id, occurred_on, recorded_on) '
            . "VALUES (:id, :id, 'Backoffice.Bank', 1, 'planted', '{}', "
            . "jsonb_build_object('actorId', CAST(:person AS TEXT)), :organization, NOW(), NOW())",
            $this->row($personId, $organizationId),
        );
    }

    private function plantSession(string $personId, string $organizationId): void
    {
        $this->owner()->executeStatement(
            'INSERT INTO iam_session (id, user_id, organization_id, status, device, expires_at, '
            . "created_at, updated_at) VALUES (:id, :person, :organization, 'ACTIVE', 'A browser', "
            . "TIMESTAMP '2100-01-01', NOW(), NOW())",
            $this->row($personId, $organizationId),
        );
    }

    private function plantDocument(string $personId, string $organizationId): void
    {
        $row = $this->row($personId, $organizationId);
        $this->owner()->executeStatement(
            'INSERT INTO document_series (id, organization_id, created_at) VALUES (:id, :organization, NOW())',
            ['id' => $row['id'], 'organization' => $organizationId],
        );
        $this->owner()->executeStatement(
            'INSERT INTO document (id, organization_id, scope_id, series_id, uploader_id, state, digest, size_bytes, '
            . 'retention_reason, legal_basis, next_scan_at, created_at, updated_at) '
            . "VALUES (:id, :organization, :scope, :id, :person, 'ready', :digest, 10, 'contract-execution', "
            . "'legitimate-interests', NOW(), NOW(), NOW())",
            [...$row, 'scope' => RandomUuid::v4()->toRfc4122(), 'digest' => \hash('sha256', $row['id'])],
        );
        $this->owner()->executeStatement(
            'INSERT INTO document_custody (id, organization_id, document_id, seq, event, actor_id, created_at) '
            . "VALUES (:id, :organization, :id, 1, 'received', :person, NOW())",
            $row,
        );
        $this->owner()->executeStatement(
            'INSERT INTO upload_intent (id, organization_id, actor_id, scope_id, state, declared_size, '
            . 'retention_reason, legal_basis, created_at, ttl_expires_at) '
            . "VALUES (:id, :organization, :person, :scope, 'declared', 10, 'contract-execution', "
            . "'legitimate-interests', NOW(), TIMESTAMPTZ '2100-01-01')",
            [...$row, 'scope' => RandomUuid::v4()->toRfc4122()],
        );
    }

    /**
     * @param string|null $organizationId whose rows are read, or `null` for every row there is
     *
     * @return list<string>
     */
    private function tablesNaming(string $personId, ?string $organizationId): array
    {
        $naming = [];

        foreach ($this->tables() as $table) {
            $found = $this->owner()->fetchOne(
                \sprintf('SELECT COUNT(*) FROM %s t WHERE to_jsonb(t)::text LIKE :person AND ', $table)
                . '(CAST(:organization AS TEXT) IS NULL OR ' . $this->organizationOf() . ' = :organization)',
                ['person' => '%' . $personId . '%', 'organization' => $organizationId],
            );

            if (0 !== $found && self::RESWEEPS !== $table) {
                $naming[] = $table;
            }
        }

        return $naming;
    }

    /**
     * Every row that is not of the organization, whole.
     *
     * @param string|null  $organizationId `null` for every row there is
     * @param list<string> $exceptTables
     *
     * @return array<string, list<mixed>> by table
     */
    private function rowsOutside(?string $organizationId, array $exceptTables = []): array
    {
        $rows = [];

        foreach (\array_diff($this->tables(), $exceptTables) as $table) {
            $rows[$table] = $this->owner()->fetchFirstColumn(
                \sprintf('SELECT to_jsonb(t)::text FROM %s t WHERE ', $table)
                . '(CAST(:organization AS TEXT) IS NULL OR ' . $this->organizationOf()
                . ' IS DISTINCT FROM :organization) ORDER BY 1',
                ['organization' => $organizationId],
            );
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function ofOrganization(string $table, string $organizationId): array
    {
        return $this->owner()->fetchAllAssociative(
            \sprintf('SELECT * FROM %s t WHERE %s = :organization', $table, $this->organizationOf()),
            ['organization' => $organizationId],
        );
    }

    /**
     * The one row that says an erasure ran: whose trail it is in, and the counts this organization reads there.
     *
     * @return array{organization_id: mixed, counts: array<string, mixed>}
     */
    private function soleEvidence(): array
    {
        /** @var list<array{organization_id: mixed, metadata: string}> $rows */
        $rows = $this->owner()->fetchAllAssociative(
            "SELECT organization_id, metadata FROM audit_log WHERE action = 'GDPR_ERASURE_EXECUTED'",
        );
        $this->assertCount(1, $rows);
        $metadata = \json_decode($rows[0]['metadata'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($metadata);
        $counts = [];

        foreach (['memberships_deleted', 'sessions_deleted', 'invitations_deleted', 'affected_rows'] as $key) {
            $counts[$key] = $metadata[$key] ?? null;
        }

        return ['organization_id' => $rows[0]['organization_id'], 'counts' => $counts];
    }

    /**
     * @return list<string>
     */
    private function tables(): array
    {
        /** @var list<string> */
        return $this->owner()->fetchFirstColumn(
            "SELECT quote_ident(tablename) FROM pg_tables WHERE schemaname = 'public' ORDER BY tablename",
        );
    }

    private function organizationOf(): string
    {
        return "COALESCE(to_jsonb(t) ->> 'organization_id', to_jsonb(t) ->> 'tenant_id')";
    }

    /**
     * @return array{id: string, person: string, organization: string}
     */
    private function row(string $personId, string $organizationId): array
    {
        return ['id' => Uuid::generate(), 'person' => $personId, 'organization' => $organizationId];
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Shared\Persistence\Infrastructure\Role;

use Doctrine\DBAL\Connection;
use LogicException;

/**
 * Makes the roles the application connects as what they have to be, on any database: a new one, one created before
 * the roles existed, and one restored from a dump, which carries no role. Running it again changes nothing that
 * matters.
 *
 * Both roles read and write rows and can do nothing else: they own no table, so they can neither alter one nor
 * switch a policy off, and no TRUNCATE is granted, because it ignores policies. The sweep role differs in one
 * attribute, `BYPASSRLS`.
 *
 * It has to run on the owner's connection, and again after a migration: the default privileges cover a table the
 * migration adds, and only a new run takes back what {@see WITHHELD} names.
 */
final readonly class DatabaseRoleProvisioner
{
    /**
     * What no statement of the application needs, per table. The schema's history is the owner's to write, and the
     * event log is never deleted from.
     */
    private const array WITHHELD = [
        'doctrine_migration_versions' => 'INSERT, UPDATE, DELETE',
        'event_store' => 'DELETE',
    ];

    public function __construct(private Connection $connection)
    {
    }

    public function provision(DatabaseCredential $runtime, DatabaseCredential $sweep): void
    {
        $owner = $this->connection->fetchOne('SELECT current_user');

        if (\in_array($owner, [$runtime->role, $sweep->role], true) || $runtime->role === $sweep->role) {
            throw new LogicException(
                'The owner, the runtime role and the sweep role must be three different database roles.',
            );
        }

        $this->connection->transactional(function () use ($runtime, $sweep): void {
            $this->connection->executeQuery("SELECT pg_advisory_xact_lock(hashtext('database_roles_provision'))");
            $this->ensureRole($runtime, bypassesPolicies: false);
            $this->ensureRole($sweep, bypassesPolicies: true);
            $this->grantTo($this->identifier($runtime->role) . ', ' . $this->identifier($sweep->role));
        });
    }

    private function ensureRole(DatabaseCredential $credential, bool $bypassesPolicies): void
    {
        $role = $this->identifier($credential->role);
        $attributes = 'LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION '
            . ($bypassesPolicies ? 'BYPASSRLS' : 'NOBYPASSRLS');
        $stored = $this->connection->fetchAssociative(
            'SELECT rolpassword, rolcanlogin AND NOT rolsuper AND NOT rolcreatedb AND NOT rolcreaterole '
            . 'AND NOT rolreplication AND rolbypassrls = CAST(:bypasses AS boolean) AS as_expected '
            . 'FROM pg_authid WHERE rolname = :role',
            ['role' => $credential->role, 'bypasses' => $bypassesPolicies ? 'true' : 'false'],
        );

        if (false === $stored) {
            $this->connection->executeStatement('CREATE ROLE ' . $role . ' ' . $attributes);
            $stored = ['rolpassword' => null, 'as_expected' => true];
        }

        // Written only when it differs: the roles belong to the whole server, and two databases provisioned at the
        // same time would otherwise update the same row and one of them would fail.
        if (true !== ($stored['as_expected'] ?? null)) {
            $this->connection->executeStatement('ALTER ROLE ' . $role . ' ' . $attributes);
        }

        $verifier = $stored['rolpassword'] ?? null;

        if (!\is_string($verifier) || !ScramVerifier::matches($verifier, $credential->password)) {
            $this->connection->executeStatement(\sprintf(
                'ALTER ROLE %s PASSWORD %s',
                $role,
                $this->connection->quote(ScramVerifier::of($credential->password)),
            ));
        }
    }

    private function grantTo(string $roles): void
    {
        $data = 'SELECT, INSERT, UPDATE, DELETE';

        foreach (
            [
                'GRANT USAGE ON SCHEMA public TO ' . $roles,
                'REVOKE ALL ON ALL TABLES IN SCHEMA public FROM ' . $roles,
                \sprintf('GRANT %s ON ALL TABLES IN SCHEMA public TO %s', $data, $roles),
                'GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO ' . $roles,
                \sprintf('ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT %s ON TABLES TO %s', $data, $roles),
                'ALTER DEFAULT PRIVILEGES IN SCHEMA public GRANT USAGE, SELECT ON SEQUENCES TO ' . $roles,
            ] as $statement
        ) {
            $this->connection->executeStatement($statement);
        }

        foreach (self::WITHHELD as $table => $privileges) {
            if (null !== $this->connection->fetchOne('SELECT to_regclass(:table)', ['table' => 'public.' . $table])) {
                $this->connection->executeStatement(
                    \sprintf('REVOKE %s ON %s FROM %s', $privileges, $table, $roles),
                );
            }
        }
    }

    private function identifier(string $role): string
    {
        return $this->connection->quoteSingleIdentifier($role);
    }
}

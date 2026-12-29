<?php

declare(strict_types=1);

namespace Erpify\Shared\Persistence\Infrastructure\Role;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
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
 * It repairs everything {@see RuntimeRoleInspector} refuses except a table the role owns: whose it should be is not
 * its to say.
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

    /** `duplicate_object`, and `unique_violation` when the other run had not committed yet. */
    private const array ALREADY_EXISTS = ['42710', '23505'];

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
        $stored = $this->stored($credential->role, $bypassesPolicies);

        if (false === $stored) {
            $this->createUnlessAnotherDatabaseDid($role, $attributes);
            $stored = $this->stored($credential->role, $bypassesPolicies);
        }

        // Written only when it differs: two databases provisioned at the same time would otherwise update the same
        // row of the server's catalogue, and one of them would fail.
        if (true !== ($stored['as_expected'] ?? null)) {
            $this->connection->executeStatement('ALTER ROLE ' . $role . ' ' . $attributes . " VALID UNTIL 'infinity'");
        }

        $verifier = $stored['rolpassword'] ?? null;

        if (!\is_string($verifier) || !ScramVerifier::matches($verifier, $credential->password)) {
            $this->connection->executeStatement(\sprintf(
                'ALTER ROLE %s PASSWORD %s',
                $role,
                $this->connection->quote(ScramVerifier::of($credential->password)),
            ));
        }

        $this->takeBackWhatWasAddedTo($credential->role);
    }

    /**
     * @return array<string, mixed>|false
     */
    private function stored(string $role, bool $bypassesPolicies): array|false
    {
        return $this->connection->fetchAssociative(
            'SELECT rolpassword, rolcanlogin AND NOT rolsuper AND NOT rolcreatedb AND NOT rolcreaterole '
            . 'AND NOT rolreplication AND rolbypassrls = CAST(:bypasses AS boolean) '
            . "AND COALESCE(rolvaliduntil, 'infinity') = 'infinity' AS as_expected "
            . 'FROM pg_authid WHERE rolname = :role',
            ['role' => $role, 'bypasses' => $bypassesPolicies ? 'true' : 'false'],
        );
    }

    /**
     * Roles belong to the whole server and the advisory lock to one database, so a run over another database can create
     * the same role in between. Its commit is what a duplicate waited for, and the role is then read like any other.
     */
    private function createUnlessAnotherDatabaseDid(string $role, string $attributes): void
    {
        try {
            $this->connection->transactional(
                fn (): int|string => $this->connection->executeStatement('CREATE ROLE ' . $role . ' ' . $attributes),
            );
        } catch (DriverException $driverException) {
            if (!\in_array($driverException->getSQLState(), self::ALREADY_EXISTS, true)) {
                throw $driverException;
            }
        }
    }

    /**
     * A membership is one `SET ROLE` away from another role's rights, and a setting stored for the role is applied to
     * each session it opens.
     */
    private function takeBackWhatWasAddedTo(string $role): void
    {
        $repairs = $this->connection->fetchFirstColumn(
            <<<'SQL'
                SELECT format('REVOKE %I FROM %I GRANTED BY %I CASCADE', g.rolname, r.rolname, b.rolname)
                FROM pg_auth_members m
                JOIN pg_roles r ON r.oid = m.member
                JOIN pg_roles g ON g.oid = m.roleid
                JOIN pg_roles b ON b.oid = m.grantor
                WHERE r.rolname = :role
                UNION ALL
                SELECT CASE WHEN d.datname IS NULL THEN format('ALTER ROLE %I RESET ALL', r.rolname)
                    ELSE format('ALTER ROLE %I IN DATABASE %I RESET ALL', r.rolname, d.datname) END
                FROM pg_db_role_setting s
                JOIN pg_roles r ON r.oid = s.setrole
                LEFT JOIN pg_database d ON d.oid = s.setdatabase
                WHERE r.rolname = :role
                SQL,
            ['role' => $role],
        );

        foreach ($repairs as $repair) {
            if (\is_string($repair)) {
                $this->connection->executeStatement($repair);
            }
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

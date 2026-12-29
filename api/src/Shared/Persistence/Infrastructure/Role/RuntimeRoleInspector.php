<?php

declare(strict_types=1);

namespace Erpify\Shared\Persistence\Infrastructure\Role;

use Doctrine\DBAL\Connection;

/**
 * Asks the server what the application's own connection may do. A role the deployment declares and the role it is
 * connected as are different claims, and only the second one decides whether a policy applies.
 */
final readonly class RuntimeRoleInspector
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @return list<string> why row-level security would not hold this connection; empty when it does
     */
    public function problems(): array
    {
        $role = $this->connection->fetchAssociative(
            <<<'SQL'
                SELECT
                    r.rolsuper AS "is a superuser",
                    r.rolbypassrls AS "has BYPASSRLS",
                    r.rolcreaterole AS "can create roles",
                    EXISTS (SELECT 1 FROM pg_auth_members m WHERE m.member = r.oid) AS "is a member of another role",
                    EXISTS (
                        SELECT 1 FROM pg_class c
                        WHERE c.relowner = r.oid AND c.relnamespace = CAST('public' AS regnamespace)
                    ) AS "owns tables"
                FROM pg_roles r
                WHERE r.rolname = session_user
                SQL,
        );

        if (false === $role) {
            return ['is not a role the server knows'];
        }

        return \array_keys(\array_filter($role, static fn (mixed $holds): bool => false !== $holds));
    }
}

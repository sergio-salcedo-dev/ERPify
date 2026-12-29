<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\Database;

use Doctrine\DBAL\Connection;
use Erpify\Tests\Support\RowSecurityPolicies;

/**
 * The row-level security policies a database holds its tables with, read off its catalogue.
 *
 * @internal test support
 */
final class TablePolicies
{
    private const string POLICIES = <<<'SQL'
        SELECT c.relname, c.relrowsecurity AND c.relforcerowsecurity AS forced, p.polpermissive AS permissive,
               p.polcmd AS command, p.polroles::text AS roles, pg_get_expr(p.polqual, p.polrelid) AS "using",
               pg_get_expr(p.polwithcheck, p.polrelid) AS "check"
        FROM pg_class c
        JOIN pg_policy p ON p.polrelid = c.oid
        WHERE c.relnamespace = 'public'::regnamespace
        SQL;

    /**
     * @return array<string, RowSecurityPolicies> by table, for the tables that have one
     */
    public static function of(Connection $connection): array
    {
        $forced = [];
        $policies = [];
        /**
         * @var list<array{
         *     relname: string, forced: bool, permissive: bool, command: string, roles: string, using: ?string,
         *     check: ?string
         * }> $rows
         */
        $rows = $connection->fetchAllAssociative(self::POLICIES);

        foreach ($rows as $row) {
            $table = $row['relname'];
            $forced[$table] = $row['forced'];
            unset($row['relname'], $row['forced']);
            $policies[$table][] = $row;
        }

        $judged = [];

        foreach ($forced as $table => $isForced) {
            $judged[$table] = new RowSecurityPolicies($isForced, $policies[$table] ?? []);
        }

        return $judged;
    }
}

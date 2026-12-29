<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\Database;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;

/**
 * The database the application is connected to, as the role that owns it.
 *
 * It is for what the application may not do and a test has to: empty a table, plant or read a row whoever it belongs
 * to, create a database. What a test asserts ABOUT the application goes through the application's own connection, or
 * it would pass where the application is refused.
 *
 * It is another session: it sees only what is committed, and waits for the locks the application's one holds.
 */
final class OwnerConnection
{
    /** @var array<string, Connection> by database */
    private static array $connections = [];

    public static function beside(Connection $application): Connection
    {
        $database = $application->getParams()['dbname'] ?? throw new RuntimeException(
            'The application names no database.',
        );

        return self::$connections[$database] ??= self::openBeside($application);
    }

    /**
     * A session of its own, closed by the caller.
     */
    public static function openBeside(Connection $application, ?string $database = null): Connection
    {
        $url = \getenv('DATABASE_OWNER_URL');
        $owner = \is_string($url) ? \parse_url($url) : false;

        if (!\is_array($owner) || !isset($owner['user'], $owner['pass'])) {
            throw new RuntimeException('DATABASE_OWNER_URL is not set: run the suite in the php container.');
        }

        $params = $application->getParams();
        $params['user'] = \rawurldecode($owner['user']);
        $params['password'] = \rawurldecode($owner['pass']);

        if (null !== $database) {
            $params['dbname'] = $database;
        }

        return DriverManager::getConnection($params);
    }

    /**
     * Rebuilds tables and their indexes without the rows earlier tests rolled back. They stay in the files until a
     * vacuum, and the planner prices an index by its pages, so a plan would depend on how often the suite has run.
     */
    public static function compact(Connection $application, string ...$tables): void
    {
        $owner = self::beside($application);
        $owner->executeStatement('VACUUM (FULL) ' . \implode(', ', $tables));
    }

    /**
     * Refreshes the planner's statistics of a table with the rows the application's open transaction wrote, which no
     * other session sees. The privilege it needs is one no statement of the application uses, so it is granted here
     * and taken back.
     *
     * ANALYZE skips a table it may not touch with a warning alone, and a session hears of a grant made by another only
     * when it takes a lock it does not hold. So one is taken, and the privilege is read back before it is relied on.
     */
    public static function letAnalyze(Connection $application, string $table): void
    {
        $role = $application->fetchOne('SELECT quote_ident(current_user)');

        if (!\is_string($role)) {
            throw new RuntimeException('The application is connected as nobody.');
        }

        $owner = self::beside($application);
        $owner->executeStatement(\sprintf('GRANT MAINTAIN ON %s TO %s', $table, $role));

        try {
            self::hearOfTheGrant($application);

            if (true !== $application->fetchOne("SELECT has_table_privilege(?, 'MAINTAIN')", [$table])) {
                throw new RuntimeException(\sprintf('ANALYZE would skip "%s".', $table));
            }

            $application->executeStatement('ANALYZE ' . $table);
        } finally {
            $owner->executeStatement(\sprintf('REVOKE MAINTAIN ON %s FROM %s', $table, $role));
        }
    }

    /**
     * The lock is given back, inside a transaction by a savepoint, so the next call takes it afresh.
     */
    private static function hearOfTheGrant(Connection $application): void
    {
        $probe = 'SELECT 1 FROM pg_ts_template LIMIT 1';

        if (!$application->isTransactionActive()) {
            $application->executeQuery($probe);

            return;
        }

        $application->createSavepoint('hear_of_the_grant');
        $application->executeQuery($probe);
        $application->rollbackSavepoint('hear_of_the_grant');
    }

    /**
     * An entity manager over a session of its own, for a repository whose own predicate is under test: held to one
     * organization by a policy, a query that forgot its predicate answers as if it had it. The caller
     * works in a transaction and rolls it back.
     */
    public static function entityManagerBeside(EntityManagerInterface $application): EntityManagerInterface
    {
        return new EntityManager(self::openBeside($application->getConnection()), $application->getConfiguration());
    }
}

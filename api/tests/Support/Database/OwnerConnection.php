<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\Database;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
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
        $params = $application->getParams();
        $database = $params['dbname'] ?? throw new RuntimeException('The application names no database.');

        return self::$connections[$database] ??= DriverManager::getConnection(self::params($application));
    }

    /**
     * A session of its own, closed by the caller.
     */
    public static function openBeside(Connection $application, ?string $database = null): Connection
    {
        $params = self::params($application);

        if (null !== $database) {
            $params['dbname'] = $database;
        }

        return DriverManager::getConnection($params);
    }

    /**
     * @phpstan-return Params
     */
    private static function params(Connection $application): array
    {
        $url = \getenv('DATABASE_OWNER_URL');
        $owner = \is_string($url) ? \parse_url($url) : false;

        if (!\is_array($owner) || !isset($owner['user'], $owner['pass'])) {
            throw new RuntimeException('DATABASE_OWNER_URL is not set: run the suite in the php container.');
        }

        return [
            ...$application->getParams(),
            'user' => \rawurldecode($owner['user']),
            'password' => \rawurldecode($owner['pass']),
        ];
    }
}

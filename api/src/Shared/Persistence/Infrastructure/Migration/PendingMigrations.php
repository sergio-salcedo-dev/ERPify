<?php

declare(strict_types=1);

namespace Erpify\Shared\Persistence\Infrastructure\Migration;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Which migrations of this code the connected database has not run. Every start runs them first, so there are some only
 * for a command that goes past the entrypoint, or while the new image waits for them.
 *
 * It compares the files with the history the migrations leave, over the application's own connection. A version the
 * database ran and this code does not have belongs to a newer release, and is not something this code owes.
 */
final readonly class PendingMigrations
{
    private const string NAMESPACE = 'DoctrineMigrations\\';

    public function __construct(
        #[Autowire('%kernel.project_dir%/migrations')]
        private string $directory,
        private Connection $connection,
    ) {
    }

    /**
     * @throws MigrationsNotShipped when this code holds none, which no release does
     *
     * @return list<string> their class names without the namespace, oldest first
     */
    public function versions(): array
    {
        $shipped = \array_map(
            static fn (string $file): string => \basename($file, '.php'),
            \glob($this->directory . '/*/Version*.php') ?: [],
        );

        if ([] === $shipped) {
            throw new MigrationsNotShipped();
        }

        \sort($shipped);
        $ran = $this->connection->fetchFirstColumn('SELECT version FROM doctrine_migration_versions');

        return \array_values(\array_filter(
            $shipped,
            static fn (string $version): bool => !\in_array(self::NAMESPACE . $version, $ran, true),
        ));
    }
}

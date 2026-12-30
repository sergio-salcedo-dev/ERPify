<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

use Doctrine\DBAL\Connection;
use Erpify\Shared\Persistence\Infrastructure\Migration\PendingMigrations;
use Erpify\Shared\Persistence\Infrastructure\Role\RuntimeRoleInspector;
use Erpify\Shared\Tenancy\Infrastructure\Registry\RegistryIsolationDebts;
use RuntimeException;

/**
 * A copy of the three tenancy registries that a test may change, read by the reader production uses.
 *
 * {@see settled()} is what they say once nothing is owed: the only state in which a second organization may be created
 * while the committed ones still name a debt.
 */
final readonly class TenancyRegistryCopy
{
    public const string TABLES = '.tenancy-table-policy';

    public const string ENTRY_POINTS = '.tenant-entry-points';

    public const string ROUTES = '.tenant-isolation-policy';

    private const array FILES = [self::TABLES, self::ENTRY_POINTS, self::ROUTES];

    private function __construct(public string $directory)
    {
    }

    public static function committed(): self
    {
        $directory = \sys_get_temp_dir() . '/tenancy-registries-' . \bin2hex(\random_bytes(8));
        \mkdir($directory);

        foreach (self::FILES as $file) {
            \copy(self::apiRoot() . '/' . $file, $directory . '/' . $file);
        }

        return new self($directory);
    }

    /**
     * Drops what is owed and nothing else.
     */
    public static function settled(): self
    {
        $copy = self::committed();

        foreach (self::FILES as $file) {
            $copy->rewrite($file, '/(?: :: unscoped)? until mt-\d+/', '');
        }

        return $copy;
    }

    public function debts(
        Connection $connection,
        ?Connection $session = null,
        ?string $migrations = null,
    ): RegistryIsolationDebts {
        return new RegistryIsolationDebts(
            $this->directory,
            $connection,
            new RuntimeRoleInspector($session ?? $connection),
            new PendingMigrations($migrations ?? self::apiRoot() . '/migrations', $connection),
        );
    }

    /**
     * @return int how many times the pattern matched
     */
    public function rewrite(string $file, string $pattern, string $replacement): int
    {
        $path = $this->directory . '/' . $file;
        $count = 0;
        $written = \preg_replace($pattern, $replacement, (string) \file_get_contents($path), -1, $count);

        if (null === $written || false === \file_put_contents($path, $written)) {
            throw new RuntimeException('The copy could not be rewritten: ' . $file);
        }

        return $count;
    }

    public function delete(string ...$files): void
    {
        foreach ($files as $file) {
            \unlink($this->directory . '/' . $file);
        }
    }

    public function discard(): void
    {
        foreach (self::FILES as $file) {
            if (\is_file($this->directory . '/' . $file)) {
                $this->delete($file);
            }
        }

        \rmdir($this->directory);
    }

    private static function apiRoot(): string
    {
        return \dirname(__DIR__, 2);
    }
}

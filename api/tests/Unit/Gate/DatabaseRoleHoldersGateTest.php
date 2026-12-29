<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Tests\Support\AllowlistFile;
use Erpify\Tests\Support\ApiSourceFiles;
use Erpify\Tests\Support\PhpSource;
use Erpify\Tests\Support\RepositoryRoot;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Yaml\Yaml;

/**
 * Who can reach the database around the row-level security policies.
 *
 * Three ways exist: the connection of the sweep role, which no policy holds; the credential of the owner; and the
 * driver's native handle, on which the setting the policies read is whatever the last statement left. A file of
 * `api/src` that takes the first is listed in `api/.tenant-bypass-allowlist`, and none takes the other two. That no
 * controller reaches the sweep connection is held by the process and not by the graph of services, where a controller
 * reaches every handler through the bus: the server is started without either credential.
 *
 * **What a green does not prove:** a connection built from a URL assembled at runtime, a service id composed from
 * parts, or what somebody runs with `docker compose exec`, which has the container's own environment.
 *
 * @internal
 */
#[CoversNothing]
final class DatabaseRoleHoldersGateTest extends TestCase
{
    private const string HOLDS_THE_SWEEP_CONNECTION = '/sweep_connection|\$?\bsweepConnection\b'
        . '|(?:\bget(?:Connection|Manager)|\bTarget)\((?:\s*\w+\s*:)?\s*[\'"]sweep[\'"]/i';

    /** A loop over the registry's connections reaches that one without naming it. */
    private const string TAKES_EVERY_CONNECTION = '/\bgetConnection(?:s|Names)\b/';

    /** `SET`, `set_config()` and `RESET` all have to name it. */
    private const string NAMES_THE_SETTING = '/\bapp\.(?:organization_id|proven_key|erased_people|projected_events)\b/';

    private const string TAKES_THE_NATIVE_HANDLE = '/\bgetNativeConnection\b/';

    private const string NAMES_THE_OWNER = '/\bDATABASE_OWNER_URL\b|\bas-database-owner\b/';

    /** The credential of the sweep role, for the command that gives the role its password. */
    private const array NAMES_THE_SWEEP_URL = [
        'Shared/Persistence/Infrastructure/Cli/ProvisionDatabaseRolesCommand.php',
    ];

    #[Test]
    public function everyHolderOfTheSweepConnectionIsListedWithItsReasonAndNoLineIsStale(): void
    {
        $listed = [];

        foreach (AllowlistFile::entries(RepositoryRoot::path() . '/api/.tenant-bypass-allowlist') as $line) {
            if (1 === \preg_match('/^(\S+)::sweep connection\s+=>\s+\S/', $line, $match)) {
                $listed[] = $match[1];
            }
        }

        \sort($listed);

        $this->assertSame($listed, $this->filesMatching(self::HOLDS_THE_SWEEP_CONNECTION));
    }

    #[Test]
    public function nothingInTheApplicationGoesAroundTheSettingThePoliciesRead(): void
    {
        $this->assertSame([], $this->filesMatching(self::TAKES_THE_NATIVE_HANDLE));
        $this->assertSame([], $this->filesMatching(self::NAMES_THE_OWNER));
        // It closes each one, in development and test, and runs no statement.
        $this->assertSame(
            ['Shared/Persistence/Infrastructure/DoctrineConnectionResetListener.php'],
            $this->filesMatching(self::TAKES_EVERY_CONNECTION),
        );
        $this->assertSame(self::NAMES_THE_SWEEP_URL, $this->filesMatching('/\bDATABASE_SWEEP_URL\b/'));
        $this->assertSame(
            ['Shared/Tenancy/Infrastructure/Dbal/RowSecuritySetting.php'],
            $this->filesMatching(self::NAMES_THE_SETTING),
        );
    }

    /** Wiring outside the source, under an environment the test container is not compiled for. */
    #[Test]
    public function noConfigurationHandsTheSweepConnectionToAService(): void
    {
        $config = RepositoryRoot::path() . '/api/config';
        $found = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($config)) as $file) {
            $this->assertInstanceOf(SplFileInfo::class, $file);

            if (
                $file->isFile()
                && 1 === \preg_match('/sweep_?connection\b/i', (string) \file_get_contents($file->getPathname()))
            ) {
                $found[] = \substr($file->getPathname(), \strlen($config) + 1);
            }
        }

        $this->assertSame([], $found);
        $this->assertFileExists($config . '/packages/doctrine.yaml');
    }

    /** The server's last words before it replaces the shell: from there on neither credential is in its environment. */
    #[Test]
    public function theProcessThatAnswersRequestsKeepsNeitherCredential(): void
    {
        $entrypoint = (string) \file_get_contents(RepositoryRoot::path() . '/api/frankenphp/docker-entrypoint.sh');
        $guard = \strpos(
            $entrypoint,
            "if [ \"\$1\" = 'frankenphp' ]; then\n\tunset DATABASE_OWNER_URL DATABASE_SWEEP_URL\nfi\n",
        );

        $this->assertIsInt($guard, 'the entrypoint no longer takes the credentials away from the server');
        $this->assertStringNotContainsString('exec docker-php-entrypoint', \substr($entrypoint, 0, $guard));
        $this->assertStringNotContainsString('as-database-owner', \substr($entrypoint, $guard));
    }

    /**
     * Read in each file that sets a service's environment, so an overlay cannot hand a worker the owner's.
     */
    #[Test]
    public function onlyThePhpServiceIsGivenTheOwner(): void
    {
        $holders = [];

        foreach (\glob(RepositoryRoot::path() . '/compose*.yaml') ?: [] as $file) {
            $compose = Yaml::parseFile($file, Yaml::PARSE_CUSTOM_TAGS);
            $services = \is_array($compose) ? ($compose['services'] ?? []) : [];

            foreach (\is_array($services) ? $services : [] as $service => $definition) {
                $environment = \is_array($definition) ? \json_encode($definition['environment'] ?? []) : '';

                if (\str_contains((string) $environment, 'DATABASE_OWNER_URL')) {
                    $holders[] = $service;
                }
            }
        }

        $this->assertSame(['php'], \array_values(\array_unique($holders)));
    }

    #[DataProvider('provideAWayAroundThePoliciesIsSeenCases')]
    #[Test]
    public function aWayAroundThePoliciesIsSeen(string $pattern, string $code): void
    {
        $this->assertMatchesRegularExpression($pattern, $code);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideAWayAroundThePoliciesIsSeenCases(): iterable
    {
        $sweep = self::HOLDS_THE_SWEEP_CONNECTION;

        yield 'by parameter name' => [$sweep, 'private Connection $sweepConnection,'];
        yield 'by service id' => [$sweep, "#[Autowire(service: 'doctrine.dbal.sweep_connection')]"];
        yield 'by the registry' => [$sweep, "\$this->registry->getConnection( 'sweep')"];
        yield 'by the registry, named' => [$sweep, "\$this->registry->getConnection(name: 'sweep')"];
        yield 'by all the connections' => [
            self::TAKES_EVERY_CONNECTION, "\$this->registry->getConnections()['sweep']",
        ];
        yield 'by target' => [$sweep, "#[Target('sweep')] private Connection \$connection"];
        yield 'by target, as autowiring names it' => [$sweep, "#[Target('sweepConnection')] Connection \$connection"];
        yield 'by named argument' => [$sweep, 'new Reader(sweepConnection: $connection)'];
        yield 'the native handle' => [self::TAKES_THE_NATIVE_HANDLE, '$connection->getNativeConnection()->exec($sql)'];
        yield 'the setting by function' => [
            self::NAMES_THE_SETTING, "SELECT set_config('app.organization_id', :id, false)",
        ];
        yield 'the setting of the key' => [self::NAMES_THE_SETTING, "SET app.proven_key = 'x'"];
        yield 'the setting of an erasure' => [self::NAMES_THE_SETTING, "SET app.erased_people = '{…}'"];
        yield 'the owner' => [self::NAMES_THE_OWNER, "#[Autowire(env: 'DATABASE_OWNER_URL')]"];
    }

    /**
     * @return list<string> the files whose code, comments removed, matches
     */
    private function filesMatching(string $pattern): array
    {
        $found = [];

        foreach (ApiSourceFiles::phpFiles() as $file) {
            $code = PhpSource::withoutComments((string) \file_get_contents($file->getPathname()));

            if (1 === \preg_match($pattern, $code)) {
                $found[] = \substr($file->getPathname(), \strlen(ApiSourceFiles::root()) + 1);
            }
        }

        \sort($found);

        return $found;
    }
}

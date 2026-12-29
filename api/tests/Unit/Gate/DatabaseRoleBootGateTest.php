<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Tests\Support\RepositoryRoot;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * What the container entrypoint does to the database before it lets the application answer, and what makes it refuse:
 * as the owner it provisions the roles, migrates and provisions again, and then, as the application, it asks whether
 * the policies hold the role it is connected as.
 *
 * `api/frankenphp/docker-entrypoint.sh` and `api/bin/as-database-owner` are RUN here, with a fake `php` that records
 * each console command with the role it would connect as and fails where a case asks it to.
 *
 * **What a green does not prove:** that the commands do what their names say, which their own tests hold, or that a
 * container runs this file as its entrypoint.
 *
 * @internal
 */
#[CoversNothing]
final class DatabaseRoleBootGateTest extends TestCase
{
    private const string PROVISION = 'owner database:roles:provision';

    private const string MIGRATE = 'owner doctrine:migrations:migrate';

    private const string ASSERT = 'app database:roles:assert';

    private const string TRANSPORT = 'app event:transport:assert-transactional';

    private const string FAKE_PHP = <<<'SH'
        #!/bin/sh
        [ "$1" = -r ] && exec "$REAL_PHP" "$@"
        [ "$1" = bin/console ] || exit 0
        case "$2" in -V) exit 0 ;; esac
        role=${DATABASE_URL#*//}
        echo "${role%%:*} $2" >> "$CALLS"
        if [ -n "$FAILS" ] && [ "${role%%:*} $2" = "$FAILS" ]; then exit "${FAILS_WITH:-1}"; fi
        SH;

    private string $directory;

    #[Override]
    protected function setUp(): void
    {
        $this->directory = \sys_get_temp_dir() . '/database-role-boot-' . \bin2hex(\random_bytes(6));

        foreach (['', '/bin', '/migrations', '/path'] as $directory) {
            \mkdir($this->directory . $directory);
        }

        \file_put_contents($this->directory . '/.env', "DATABASE_URL=\n");
        \file_put_contents($this->directory . '/calls', '');
        \file_put_contents($this->directory . '/migrations/Version1.php', '');
        \copy(self::api() . '/bin/as-database-owner', $this->directory . '/bin/as-database-owner');
        \chmod($this->directory . '/bin/as-database-owner', 0o755);

        $commands = [
            'php' => self::FAKE_PHP,
            'composer' => "#!/bin/sh\n",
            'docker-php-entrypoint' => "#!/bin/sh\necho \"served \$1\" >> \"\$CALLS\"\n",
        ];

        foreach ($commands as $name => $body) {
            \file_put_contents($this->directory . '/path/' . $name, $body);
            \chmod($this->directory . '/path/' . $name, 0o755);
        }
    }

    #[Override]
    protected function tearDown(): void
    {
        (new Process(['rm', '-r', $this->directory]))->mustRun();
    }

    #[Test]
    public function theOwnerPreparesTheDatabaseAndTheApplicationIsCheckedLast(): void
    {
        $this->assertSame([0, [
            'owner dbal:run-sql',
            self::PROVISION,
            self::MIGRATE,
            self::PROVISION,
            self::ASSERT,
            self::TRANSPORT,
            'served frankenphp',
        ]], $this->boot('frankenphp'));
    }

    /** A worker is not given the owner: it changes nothing and is checked all the same. */
    #[Test]
    public function aProcessWithoutTheOwnerIsCheckedToo(): void
    {
        $this->assertSame(
            [0, ['app dbal:run-sql', self::ASSERT, self::TRANSPORT, 'served php']],
            $this->boot('php', ['DATABASE_OWNER_URL' => false]),
        );
        [$exit, $calls] = $this->boot('php', ['DATABASE_OWNER_URL' => false, 'FAILS' => self::ASSERT]);
        $this->assertSame([1, self::ASSERT], [$exit, $calls[\count($calls) - 1]]);
    }

    #[Test]
    public function theServerRefusesToStartWithoutTheOwner(): void
    {
        $this->assertSame([1, []], $this->boot('frankenphp', ['DATABASE_OWNER_URL' => false]));
    }

    #[DataProvider('provideNothingIsServedAfterARefusalCases')]
    #[Test]
    public function nothingIsServedAfterARefusal(string $refused, int $with): void
    {
        [$exit, $calls] = $this->boot('frankenphp', ['FAILS' => $refused, 'FAILS_WITH' => (string) $with]);

        $this->assertNotSame(0, $exit);
        $this->assertSame($refused, $calls[\count($calls) - 1]);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function provideNothingIsServedAfterARefusalCases(): iterable
    {
        yield 'the roles cannot be provisioned' => [self::PROVISION, 1];
        yield 'a migration refuses' => [self::MIGRATE, 7];
        yield 'the policies do not hold the role' => [self::ASSERT, 1];
        yield 'the check itself breaks' => [self::ASSERT, 255];
    }

    /**
     * @param array<string, string|false> $environment
     *
     * @return array{int|null, list<string>} the exit code and what was run, in order
     */
    private function boot(string $command, array $environment = []): array
    {
        \file_put_contents($this->directory . '/calls', '');
        $process = new Process(
            ['sh', self::api() . '/frankenphp/docker-entrypoint.sh', $command],
            $this->directory,
            $environment + [
                'PATH' => $this->directory . '/path:' . (\getenv('PATH') ?: '/usr/bin:/bin'),
                'REAL_PHP' => PHP_BINARY,
                'CALLS' => $this->directory . '/calls',
                'DATABASE_URL' => 'postgresql://app:first@database/db',
                'DATABASE_OWNER_URL' => 'postgresql://owner:second@database/db',
                'FAILS' => '',
                'APP_ENV' => 'dev',
                'CONTAINER_LOG_MIRROR' => false,
                'DOCUMENTS_STORAGE_PATH' => false,
                'STORAGE_LOCAL_PATH' => false,
            ],
        );
        $process->run();

        return [
            $process->getExitCode(),
            \array_values(\array_filter(\explode("\n", (string) \file_get_contents($this->directory . '/calls')))),
        ];
    }

    private static function api(): string
    {
        return RepositoryRoot::path() . '/api';
    }
}

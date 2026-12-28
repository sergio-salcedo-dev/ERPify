<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate;

use CurlHandle;
use Doctrine\DBAL\Connection;
use Erpify\Tests\Functional\Gate\TenantIsolation\SeededOrganization;
use Erpify\Tests\Functional\Gate\TenantIsolation\TenantRows;
use Erpify\Tests\Functional\Gate\TenantIsolation\TwoOrganizations;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\RowSecurityReset\ProbeKernel;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * A request leaves nothing of its organization to the one that follows it on the same database session.
 *
 * It is asked of Caddy and one worker, because a connection outlives a request only there; and of a server of its
 * own in `prod`, because in `dev` a listener closes the connections between requests, which would answer for the
 * property under test. Each case first shows that the idle connection still held the organization: without that, the
 * empty answer after it proves nothing.
 *
 * Two messages of one worker are TenantStampPropagationFunctionalTest's.
 *
 * @internal
 */
#[CoversNothing]
final class RowSecurityResetGateTest extends KernelTestCase
{
    use ResolvesContainerServices;

    private const int SECONDS_TO_BOOT = 90;

    private Process $server;

    private string $cacheDir;

    /** @var non-empty-string */
    private string $origin;

    private SeededOrganization $organization;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        [$this->organization] = (new TwoOrganizations($container, new TenantRows($container)))->seed();
        $this->serve();
    }

    protected function tearDown(): void
    {
        $this->server->stop();
        (new Filesystem())->remove($this->cacheDir);
        (new TenantRows(self::getContainer()))->empty();
        parent::tearDown();
    }

    #[Test]
    public function aRequestOfNobodyReadsNothingOnTheSessionOfTheRequestBeforeIt(): void
    {
        $administrator = $this->browser();
        $this->assertSame(204, $this->send($administrator, '/api/v1/backoffice/login', body: \json_encode([
            'email' => $this->service(Connection::class)->fetchOne(
                'SELECT email FROM identity_user WHERE id = ?',
                [$this->organization->administratorId],
            ),
            'password' => TwoOrganizations::PASSWORD,
        ], JSON_THROW_ON_ERROR))[0]);
        $sessions = [];

        foreach (['itself' => 200, 'an exception' => 500, 'a transaction left open' => 200] as $end => $expected) {
            [$status, $body] = $this->send($administrator, '/api/v1/backoffice/banks', $end);
            $this->assertSame($expected, $status, $end . ': ' . $body);

            if (200 === $expected) {
                $this->assertStringContainsString($this->organization->value('bank'), $body);
            }

            $answer = $this->whatNobodyReads();
            $this->assertSame($this->organization->id, $answer['held'], $end . ': the connection held nobody already');
            $this->assertSame('', $answer['seen'], $end);
            $this->assertSame(0, $answer['banks'], $end);
            $sessions[] = $answer['session'];
        }

        $this->assertCount(1, \array_unique($sessions), 'the requests did not share a database session');
    }

    /**
     * @return array{held: mixed, seen: mixed, banks: mixed, session: int}
     */
    private function whatNobodyReads(): array
    {
        $answer = \json_decode($this->send($this->browser(), ProbeKernel::PATH)[1], true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($answer);
        $this->assertIsInt($answer['session'] ?? null);

        return [
            'held' => $answer['held'] ?? null,
            'seen' => $answer['seen'] ?? null,
            'banks' => $answer['banks'] ?? null,
            'session' => $answer['session'],
        ];
    }

    private function browser(): CurlHandle
    {
        $browser = \curl_init();
        $this->assertInstanceOf(CurlHandle::class, $browser);

        return $browser;
    }

    private function serve(): void
    {
        $root = \dirname(__DIR__, 2) . '/Support/RowSecurityReset';
        $port = $this->freePort();
        $this->origin = 'http://localhost:' . $port;
        $this->cacheDir = \sys_get_temp_dir() . '/' . \uniqid('row-security-reset-', true);
        $this->server = new Process(['frankenphp', 'run', '--config', $root . '/Caddyfile'], env: [
            'APP_ENV' => 'prod',
            'APP_DEBUG' => '0',
            'APP_SECRET' => \bin2hex(\random_bytes(16)),
            'AUDIT_KEK' => \bin2hex(\random_bytes(16)),
            'DATABASE_URL' => $this->databaseUrl(),
            'PHPUNIT_RUNNING' => false,
            // What the suite's own dotenv loaded is not the child's: it reads the files of its own environment.
            'SYMFONY_DOTENV_VARS' => false,
            'RATE_LIMIT_ANONYMOUS_API_LIMIT' => false,
            'APP_SHARE_DIR' => $this->cacheDir,
            'SENTRY_DSN' => '',
            ProbeKernel::CACHE_DIR => $this->cacheDir,
            'ROW_SECURITY_PROBE_ROOT' => $root,
            'ROW_SECURITY_PROBE_PORT' => (string) $port,
        ], timeout: null);
        $this->server->start();

        for ($waited = 0; $waited < self::SECONDS_TO_BOOT * 10; ++$waited) {
            if (200 === $this->send($this->browser(), ProbeKernel::PATH)[0]) {
                return;
            }

            $this->assertTrue($this->server->isRunning(), $this->server->getErrorOutput());
            \usleep(100_000);
        }

        $this->fail('The server did not answer: ' . $this->server->getErrorOutput());
    }

    /** The database this suite is connected to, for a process whose configuration adds no suffix to its name. */
    private function databaseUrl(): string
    {
        $params = $this->service(Connection::class)->getParams();

        return \sprintf(
            'postgresql://%s:%s@%s:%d/%s?serverVersion=%s&charset=utf8',
            \rawurlencode($params['user'] ?? ''),
            \rawurlencode($params['password'] ?? ''),
            $params['host'] ?? '',
            $params['port'] ?? 5432,
            $params['dbname'] ?? '',
            $params['serverVersion'] ?? '',
        );
    }

    private function freePort(): int
    {
        $socket = \stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($socket);
        $name = (string) \stream_socket_get_name($socket, false);
        \fclose($socket);

        return (int) \substr($name, (int) \strrpos($name, ':') + 1);
    }

    /**
     * @param CurlHandle $client keeps the cookies it is given, so one is one browser
     *
     * @return array{int, string} the status, 0 when nothing answered, and the body
     */
    private function send(CurlHandle $client, string $path, string $endsBy = '', ?string $body = null): array
    {
        \curl_setopt_array($client, [
            CURLOPT_URL => $this->origin . $path,
            CURLOPT_COOKIEFILE => '',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Content-Type: application/json',
                'Origin: ' . $this->origin,
                ProbeKernel::ENDS_BY . ': ' . $endsBy,
            ],
        ]);
        null === $body
            ? \curl_setopt($client, CURLOPT_HTTPGET, true)
            : \curl_setopt($client, CURLOPT_POSTFIELDS, $body);
        $answer = \curl_exec($client);

        return [\curl_getinfo($client, CURLINFO_RESPONSE_CODE), \is_string($answer) ? $answer : ''];
    }
}

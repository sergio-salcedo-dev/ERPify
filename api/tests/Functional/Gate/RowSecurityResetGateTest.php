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
 * A request leaves nothing of its organization, nor of what it had proven, whom it erased or what it projected, to the
 * one that follows it on the same database session.
 *
 * It is asked of Caddy and one worker, because a connection outlives a request only there; and of a server of its
 * own in `prod`, because in `dev` a listener closes the connections between requests, which would answer for the
 * property under test. Every request goes through the whole application, the one of nobody included, and nothing here
 * resets a service. Each case first shows that the idle connection still held the organization, on the database
 * session the request before left: without that, the empty answer after it proves nothing.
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

    private const string BANKS = '/api/v1/backoffice/banks';

    /** How the request of the organization ends, and its status. */
    private const array ENDINGS = [
        'itself' => 200,
        'an exception' => 500,
        'a transaction left open' => 200,
        'a transaction rolled back' => 200,
        'a savepoint rolled back' => 200,
        'a connection dropped' => 200,
        'a query once answered' => 200,
    ];

    /** What a request of nobody reads. */
    private const array NOTHING = [
        'seen' => '',
        'banks' => 0,
        'seenKey' => '',
        'sessions' => 0,
        'seenPeople' => '',
        'seenEvents' => '',
        'log' => 0,
        'trail' => 0,
    ];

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
        $reads = [];

        foreach ([null, $this->organization->administratorId] as $key) {
            $people = null === $key ? '' : \sprintf('{%s}', $key);
            $events = null === $key ? '' : \sprintf('{%s}', ProbeKernel::PROJECTED);

            foreach (self::ENDINGS as $ending => $expected) {
                $end = $ending . (null === $key ? '' : ', with a proven key, an erasure and a projection');
                [$status, $body, $own] = $this->send($administrator, self::BANKS, $ending, provenKey: $key);
                $this->assertSame($expected, $status, $end . ': ' . $body);
                $this->assertSame([$this->organization->id, true], [$own['seen'], 0 < $own['banks']], $end);
                $this->assertSame([$key ?? '', true], [$own['seenKey'], 0 < $own['sessions']], $end);
                $this->assertSame([$people, true], [$own['seenPeople'], 0 < $own['trail']], $end);
                $this->assertSame([$events, null === $key ? 1 : 2], [$own['seenEvents'], $own['log']], $end);

                [$status, , $nobody] = $this->send($this->browser(), self::BANKS);
                $this->assertSame(401, $status, $end);
                $this->assertSame($own['session'], $nobody['session'], $end . ': another database session answered');
                $this->assertSame($this->organization->id, $nobody['held'], $end . ': it held nobody already');
                $this->assertSame($key ?? '', $nobody['heldKey'], $end . ': it held another key');
                $this->assertSame($people, $nobody['heldPeople'], $end . ': it held other people');
                $this->assertSame($events, $nobody['heldEvents'], $end . ': it held other events');
                $reads[$end] = \array_intersect_key($nobody, self::NOTHING);
                $session = $nobody['session'];
                $this->assertIsInt($session);
                $sessions[] = $session;
            }
        }

        $this->assertSame(\array_fill_keys(\array_keys($reads), self::NOTHING), $reads);
        // Each drop, one with a key and one without, opens another session, and nothing else does.
        $this->assertCount(3, \array_unique($sessions), 'the requests did not share a database session');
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
            if (401 === $this->send($this->browser(), self::BANKS)[0]) {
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
     * @return array{
     *     int,
     *     string,
     *     array{
     *         held: mixed, seen: mixed, banks: mixed, heldKey: mixed, seenKey: mixed, sessions: mixed,
     *         heldPeople: mixed, seenPeople: mixed, trail: mixed, heldEvents: mixed, seenEvents: mixed, log: mixed,
     *         session: mixed
     *     }
     * } the status, 0 when nothing answered, the body and what the request read
     */
    private function send(
        CurlHandle $client,
        string $path,
        string $endsBy = '',
        ?string $body = null,
        ?string $provenKey = null,
    ): array {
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
                ...(null === $provenKey ? [] : [ProbeKernel::PROVEN_KEY . ': ' . $provenKey]),
            ],
        ]);
        null === $body
            ? \curl_setopt($client, CURLOPT_HTTPGET, true)
            : \curl_setopt($client, CURLOPT_POSTFIELDS, $body);
        $read = '';
        \curl_setopt($client, CURLOPT_HEADERFUNCTION, static function ($client, string $line) use (&$read): int {
            if (0 === \stripos($line, ProbeKernel::READ . ':')) {
                $read = \substr($line, \strlen(ProbeKernel::READ) + 1);
            }

            return \strlen($line);
        });
        $answer = \curl_exec($client);
        $read = \json_decode($read, true) ?? [];
        $this->assertIsArray($read);

        return [
            \curl_getinfo($client, CURLINFO_RESPONSE_CODE),
            \is_string($answer) ? $answer : '',
            [
                'held' => $read['held'] ?? null,
                'seen' => $read['seen'] ?? null,
                'banks' => $read['banks'] ?? null,
                'heldKey' => $read['heldKey'] ?? null,
                'seenKey' => $read['seenKey'] ?? null,
                'sessions' => $read['sessions'] ?? null,
                'heldPeople' => $read['heldPeople'] ?? null,
                'seenPeople' => $read['seenPeople'] ?? null,
                'heldEvents' => $read['heldEvents'] ?? null,
                'seenEvents' => $read['seenEvents'] ?? null,
                'log' => $read['log'] ?? null,
                'trail' => $read['trail'] ?? null,
                'session' => $read['session'] ?? null,
            ],
        ];
    }
}

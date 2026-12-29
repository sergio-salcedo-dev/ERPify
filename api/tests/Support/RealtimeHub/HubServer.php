<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\RealtimeHub;

use CurlHandle;
use RuntimeException;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Process\Process;

/**
 * The application, its worker and its hub on a port of their own, over the database given: the image's FrankenPHP with
 * the `mercure` block of `frankenphp/Caddyfile` as it is written there, except for the file its history lives in.
 */
final readonly class HubServer
{
    private const int SECONDS_TO_BOOT = 90;

    private const string CONFIGURED_HISTORY = 'path /data/mercure.db';

    private const string LOG = 'server.log';

    /** What the server is given of the environment of the suite: how to run PHP here, and the hub's keys. */
    public const array INHERITED = [
        'GODEBUG',
        'HOME',
        'MERCURE_JWT_SECRET',
        'MERCURE_PUBLISHER_JWT_KEY',
        'MERCURE_SUBSCRIBER_JWT_KEY',
        'PATH',
        'PHP_INI_DIR',
        'PHP_INI_SCAN_DIR',
        'XDG_CONFIG_HOME',
        'XDG_DATA_HOME',
    ];

    private Process $server;

    private string $directory;

    /** @var array<string, false|string> */
    private array $environment;

    /** @var non-empty-string */
    public string $origin;

    public function __construct(string $databaseUrl)
    {
        $port = self::freePort();
        $this->origin = 'http://localhost:' . $port;
        $this->directory = \sys_get_temp_dir() . '/' . \uniqid('realtime-hub-', true);
        $this->environment = [
            // Dotenv sets its variables there and not for `getenv()`, and `Process` hands both to its child.
            ...\array_fill_keys(\array_map(\strval(...), Request::createFromGlobals()->server->keys()), false),
            ...self::committedDefaults(),
            ...\array_intersect_key(\getenv(), \array_flip(self::INHERITED)),
            'APP_ENV' => 'prod',
            'APP_DEBUG' => '0',
            'APP_SECRET' => \bin2hex(\random_bytes(16)),
            'APP_SHARE_DIR' => $this->directory,
            'AUDIT_KEK' => \bin2hex(\random_bytes(16)),
            'DATABASE_URL' => $databaseUrl,
            'DOCUMENTS_STORAGE_PATH' => $this->directory . '/documents',
            'MAILER_DSN' => 'null://null',
            'MERCURE_URL' => $this->hub(),
            'MERCURE_PUBLIC_URL' => $this->hub(),
            'MERCURE_EXTRA_DIRECTIVES' => '',
            'RATE_LIMIT_ANONYMOUS_API_LIMIT' => '1000',
            'STORAGE_LOCAL_PATH' => $this->directory . '/storage',
            'XDEBUG_MODE' => 'off',
            HubKernel::CACHE_DIR => $this->directory,
        ];
        $files = new Filesystem();
        $files->dumpFile($this->directory . '/Caddyfile', $this->configuration($port));
        // To a file: a pipe nobody reads fills up and stalls the server.
        $this->server = Process::fromShellCommandline(
            \sprintf(
                'exec frankenphp run --config "$%1$s/Caddyfile" >"$%1$s/%2$s" 2>&1',
                HubKernel::CACHE_DIR,
                self::LOG,
            ),
            env: $this->environment,
            timeout: null,
        );
        $this->server->start();
        $this->waitForTheApplication();
    }

    /** @return non-empty-string */
    public function hub(): string
    {
        return $this->origin . '/.well-known/mercure';
    }

    /** The hub's answer to a private update, sent by whoever holds the token. */
    public function publish(string $token, string $topic): int
    {
        return $this->post($token, ['topic' => $topic, 'data' => '{}', 'private' => 'on']);
    }

    public function publishInPublic(string $token, string $topic): int
    {
        return $this->post($token, ['topic' => $topic, 'data' => '{}']);
    }

    /** @return array<string, string> the environment the running server holds, as the system tells it */
    public function environment(): array
    {
        $environment = (string) \file_get_contents('/proc/' . $this->server->getPid() . '/environ');
        $held = [];

        foreach (\explode("\0", $environment) as $line) {
            [$name, $value] = \explode('=', $line, 2) + ['', ''];
            $held[$name] = $value;
        }

        return \array_diff_key($held, ['' => '']);
    }

    /** @return array<string, string> the values of `api/.env`, which the repository holds */
    public static function committedDefaults(): array
    {
        $values = [];
        $file = (string) \file_get_contents(\dirname(__DIR__, 3) . '/.env');

        foreach ((new Dotenv())->parse($file) as $name => $value) {
            if (\is_string($value)) {
                $values[(string) $name] = $value;
            }
        }

        return $values;
    }

    /** Has the real worker deliver what waits in the queue. */
    public function deliver(int $messages): void
    {
        (new Process(
            [
                PHP_BINARY,
                __DIR__ . '/console.php',
                'messenger:consume',
                'async',
                '--limit=' . $messages,
                '--time-limit=30',
            ],
            env: $this->environment,
            timeout: 90,
        ))->mustRun();
    }

    public function stop(): void
    {
        $this->server->stop();
        (new Filesystem())->remove($this->directory);
    }

    private function configuration(int $port): string
    {
        $caddyfile = (string) \file_get_contents(\dirname(__DIR__, 3) . '/frankenphp/Caddyfile');

        if (
            1 !== \preg_match('/^\tmercure \{\n.*?^\t\}\n/ms', $caddyfile, $found)
            || !\str_contains($found[0], self::CONFIGURED_HISTORY)
        ) {
            throw new RuntimeException('frankenphp/Caddyfile holds no mercure block this server can take.');
        }

        return \strtr(<<<'CADDYFILE'
            {
            	admin off
            	auto_https off
            	frankenphp {
            		num_threads 2
            		worker {
            			file %root/worker.php
            			num 1
            		}
            	}
            }
            http://:%port {
            	root * %root
            %hub
            	@app not path /.well-known/mercure*
            	rewrite @app /worker.php
            	php_server
            }

            CADDYFILE, [
            '%root' => __DIR__,
            '%port' => (string) $port,
            '%hub' => \str_replace(self::CONFIGURED_HISTORY, 'path ' . $this->directory . '/hub.db', $found[0]),
        ]);
    }

    private function waitForTheApplication(): void
    {
        for ($waited = 0; $waited < self::SECONDS_TO_BOOT * 10; ++$waited) {
            $request = \curl_init($this->origin . '/api/v1/sessions');

            if (false === $request) {
                break;
            }

            \curl_setopt_array($request, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
            \curl_exec($request);

            if (401 === \curl_getinfo($request, CURLINFO_RESPONSE_CODE)) {
                return;
            }

            if (!$this->server->isRunning()) {
                break;
            }

            \usleep(100_000);
        }

        $said = \file_get_contents($this->directory . '/' . self::LOG);
        $this->stop();

        throw new RuntimeException('The server did not answer: ' . $said);
    }

    /** @param array<string, string> $update */
    private function post(string $token, array $update): int
    {
        $request = \curl_init($this->hub());
        \assert($request instanceof CurlHandle);
        \curl_setopt_array($request, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token],
            CURLOPT_POSTFIELDS => \http_build_query($update),
        ]);
        \curl_exec($request);

        return \curl_getinfo($request, CURLINFO_RESPONSE_CODE);
    }

    private static function freePort(): int
    {
        $socket = \stream_socket_server('tcp://127.0.0.1:0');

        if (false === $socket) {
            throw new RuntimeException('No port is free.');
        }

        $name = (string) \stream_socket_get_name($socket, false);
        \fclose($socket);

        return (int) \substr($name, (int) \strrpos($name, ':') + 1);
    }
}

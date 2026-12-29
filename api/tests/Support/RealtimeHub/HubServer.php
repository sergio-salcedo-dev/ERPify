<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\RealtimeHub;

use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * The application, its worker and its hub on a port of their own, over the database given: the image's FrankenPHP with
 * the `mercure` block of `frankenphp/Caddyfile` as it is written there, except for the file its history lives in.
 */
final readonly class HubServer
{
    private const int SECONDS_TO_BOOT = 90;

    private const string CONFIGURED_HISTORY = 'path /data/mercure.db';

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
            'APP_ENV' => 'prod',
            'APP_DEBUG' => '0',
            'APP_SECRET' => \bin2hex(\random_bytes(16)),
            'AUDIT_KEK' => \bin2hex(\random_bytes(16)),
            'DATABASE_URL' => $databaseUrl,
            'MAILER_DSN' => 'null://null',
            'MERCURE_URL' => $this->hub(),
            'MERCURE_PUBLIC_URL' => $this->hub(),
            'MERCURE_EXTRA_DIRECTIVES' => '',
            'PHPUNIT_RUNNING' => false,
            // What the suite's own dotenv loaded is not the child's: it reads the files of its own environment.
            'SYMFONY_DOTENV_VARS' => false,
            'APP_SHARE_DIR' => $this->directory,
            'RATE_LIMIT_ANONYMOUS_API_LIMIT' => '1000',
            'SENTRY_DSN' => '',
            HubKernel::CACHE_DIR => $this->directory,
        ];
        $files = new Filesystem();
        $files->dumpFile($this->directory . '/Caddyfile', $this->configuration($port));
        $this->server = new Process(
            ['frankenphp', 'run', '--config', $this->directory . '/Caddyfile'],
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

        $said = $this->server->getErrorOutput();
        $this->stop();

        throw new RuntimeException('The server did not answer: ' . $said);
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

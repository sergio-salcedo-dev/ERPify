<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Tests\Support\RepositoryRoot;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/**
 * In production no PHP service starts under a weak application secret: the container entrypoint refuses an
 * `APP_SECRET` that is unset, shorter than the floor, or a value committed beside the application. Nothing
 * inside the application notices such a secret — the keyset cursor's seal and the throttles' HMACs keep
 * working under a key anybody holds — so the refusal is the control.
 *
 * The guard is the marked region of `api/frankenphp/docker-entrypoint.sh`, and it is RUN here, in a directory
 * holding the repository's own committed env files, rather than read. Beside it: the region is the first thing
 * the script does, every service of `compose.prod.yaml` running the PHP image hands it the variable, and the
 * deploy-time check (`scripts/deploy/lib/prod-env.sh`) holds the same floor.
 *
 * What a green cannot see: an image whose entrypoint is not this file, a container started with another
 * `--entrypoint`, a secret that is long, uncommitted and still guessable, and whether the dev image in use was
 * rebuilt since the script changed.
 *
 * @internal
 */
#[CoversNothing]
final class ApplicationSecretGuardGateTest extends TestCase
{
    private const string ENTRYPOINT = '/api/frankenphp/docker-entrypoint.sh';

    private const string REGION = '/^# >>> app-secret-guard\n(.*?)^# <<< app-secret-guard\n/ms';

    private const string PHP_IMAGE = 'app-php-prod';

    #[Test]
    #[DataProvider('provideTheGuardRefusesAWeakSecretInProductionOnlyCases')]
    public function theGuardRefusesAWeakSecretInProductionOnly(string $environment, string $secret, int $exit): void
    {
        $directory = \sys_get_temp_dir() . '/app-secret-guard-' . \bin2hex(\random_bytes(6));
        \mkdir($directory);

        try {
            foreach ($this->committedEnvFiles() as $name => $contents) {
                \file_put_contents($directory . '/' . $name, $contents);
            }

            $process = new Process(
                ['sh', '-c', "set -e\n" . $this->guard()],
                $directory,
                ['APP_ENV' => $environment, 'APP_SECRET' => $secret],
            );
            $process->run();

            $this->assertSame($exit, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
            $this->assertStringNotContainsString(
                '' === $secret ? "\0" : $secret,
                $process->getOutput(),
                'The refusal names the secret.',
            );
        } finally {
            \array_map(\unlink(...), \glob($directory . '/{,.}[!.]*', GLOB_BRACE) ?: []);
            \rmdir($directory);
        }
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function provideTheGuardRefusesAWeakSecretInProductionOnlyCases(): iterable
    {
        yield 'prod, unset' => ['prod', '', 1];
        yield 'prod, one character short of the floor' => ['prod', \str_repeat('a', 31), 1];
        yield 'prod, the secret the dev env file commits' => ['prod', self::devSecret(), 1];
        yield 'prod, what openssl rand -hex 16 yields' => ['prod', '9f2c4e6a8b0d1f3e5a7c9e0b2d4f6a8c', 0];
        yield 'dev, unset' => ['dev', '', 0];
        yield 'test, a short secret' => ['test', 'short', 0];
    }

    #[Test]
    public function theCommittedDevSecretWouldPassTheFloorAlone(): void
    {
        // The reason the committed-value arm exists: a length floor does not refuse a public 32-character value.
        $this->assertGreaterThanOrEqual($this->entrypointFloor(), \strlen(self::devSecret()));
    }

    #[Test]
    public function theGuardIsTheFirstThingTheEntrypointDoes(): void
    {
        $script = $this->entrypoint();
        $guardAt = \strpos($script, '# >>> app-secret-guard');

        $this->assertIsInt($guardAt);
        $this->assertSame("#!/bin/sh\nset -e\n\n", \substr($script, 0, $guardAt));
    }

    #[Test]
    public function everyProductionServiceOnThePhpImageHandsTheGuardTheSecret(): void
    {
        $compose = Yaml::parseFile(self::root() . '/compose.prod.yaml');
        $this->assertIsArray($compose);
        $services = $compose['services'] ?? null;
        $this->assertIsArray($services);
        $checked = [];

        foreach ($services as $name => $service) {
            $image = \is_array($service) ? $service['image'] ?? null : null;

            if (!\is_array($service) || !\is_string($image) || !\str_contains($image, self::PHP_IMAGE)) {
                continue;
            }

            $this->assertArrayNotHasKey('entrypoint', $service, $name . ' replaces the guarded entrypoint.');
            $environment = $service['environment'] ?? [];
            $this->assertIsArray($environment);
            $secret = $environment['APP_SECRET'] ?? null;
            $this->assertIsString($secret, $name . ' is not handed APP_SECRET.');
            $this->assertStringStartsWith(
                '${APP_SECRET:?',
                $secret,
                $name . ' must receive APP_SECRET from the deployment, required.',
            );
            $checked[] = $name;
        }

        $this->assertSame(['php', 'messenger_worker', 'scheduler_worker'], $checked);
    }

    #[Test]
    public function theDeployCheckHoldsTheSameFloor(): void
    {
        $deploy = (string) \file_get_contents(self::root() . '/scripts/deploy/lib/prod-env.sh');

        $this->assertSame(1, \preg_match('/^PROD_APP_SECRET_FLOOR=(\d+)$/m', $deploy, $floor));
        $this->assertSame($this->entrypointFloor(), (int) $floor[1]);
    }

    private function entrypointFloor(): int
    {
        $this->assertSame(1, \preg_match('/^\tAPP_SECRET_FLOOR=(\d+)$/m', $this->guard(), $floor));

        return (int) $floor[1];
    }

    private function guard(): string
    {
        $this->assertSame(1, \preg_match(self::REGION, $this->entrypoint(), $region), 'The guard region is gone.');

        return $region[1];
    }

    private function entrypoint(): string
    {
        return (string) \file_get_contents(self::root() . self::ENTRYPOINT);
    }

    /**
     * The env files the repository commits beside the application, by name.
     *
     * @return array<string, string>
     */
    private function committedEnvFiles(): array
    {
        $files = [];

        foreach (\glob(self::root() . '/api/.env*') ?: [] as $path) {
            $files[\basename($path)] = (string) \file_get_contents($path);
        }

        $this->assertArrayHasKey('.env', $files);
        $this->assertArrayHasKey('.env.dev', $files);

        return $files;
    }

    /**
     * @return array<string, string> the APP_SECRET each committed env file declares, unquoted
     */
    private static function committedSecrets(): array
    {
        $secrets = [];

        foreach (\glob(self::root() . '/api/.env*') ?: [] as $path) {
            if (1 === \preg_match('/^APP_SECRET=(.*)$/m', (string) \file_get_contents($path), $declared)) {
                $secrets[\basename($path)] = \trim($declared[1], '"\'');
            }
        }

        return $secrets;
    }

    private static function devSecret(): string
    {
        return self::committedSecrets()['.env.dev']
            ?? throw new RuntimeException('api/.env.dev no longer declares an APP_SECRET.');
    }

    private static function root(): string
    {
        return RepositoryRoot::path() ?? throw new RuntimeException(
            'The repository root is unreachable (the read-only `./` bind mount at /app/repo of compose.dev.yaml).',
        );
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Documents\Document\Domain\Preview\PreviewPolicy;
use Erpify\Documents\Document\Domain\UploadLimits;
use Erpify\Tests\Support\ComposeStackCommands;
use Erpify\Tests\Support\Dig;
use Erpify\Tests\Support\RepositoryRoot;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The page renderer decodes files an uploader chose, so what it is allowed to hold and to reach is the control. This
 * gate reads the three artifacts that decide it — `renderer/render_server.py`, `renderer/Dockerfile` and the
 * `renderer` service as the stack Compose MERGES for dev and for production — and refuses a renderer that could keep
 * plaintext, hold a secret, or reach anything but the services that call it.
 *
 * What a green proves:
 * - the server's bounds are the ones `PreviewPolicy` repeats (the API refuses on them before it opens a socket, so a
 *   drift would be a request the server answers `bad-request` to, which reads as an outage), its input ceiling
 *   admits every accepted original, and its work directory holds every concurrent render at those bounds;
 * - the server reads no environment and starts no shell;
 * - the image is built FROM a digest-pinned base, runs as its unprivileged user and declares no `ENV` or `ARG`;
 * - the merged service has no environment, env file, secret, volume, published port, added capability or
 *   privilege; a read-only root; a tmpfs work directory; no swap (`memswap_limit` equal to `mem_limit`, literals);
 *   core dumps off; a process ceiling; and the bounded log every service declares;
 * - in production it has no profile, drops every capability, forbids new privileges and joins `backend` alone,
 *   which is internal and which `php` — the one caller — joins; in dev it sits behind the `renderer` profile.
 *
 * What it does not prove: that the deployed container runs this image or that Docker enforces these limits; that
 * poppler honours the resource limits the server sets (the opt-in `make php.renderer.integration` runs the real
 * one); anything about the Debian packages the image installs, which float within the pinned base; or that a
 * constant read here by name is the one the server's code path uses — the names are matched as module-level
 * assignments, so a bound applied through another variable is invisible.
 *
 * @internal
 */
#[CoversNothing]
final class DocumentRendererGateTest extends TestCase
{
    #[Test]
    public function theServersBoundsAreTheOnesTheApiRepeats(): void
    {
        $this->assertSame(PreviewPolicy::MAX_INPUT_BYTES, $this->constant('MAX_INPUT_BYTES'));
        $this->assertSame(PreviewPolicy::MAX_RENDERED_BYTES, $this->constant('MAX_OUTPUT_BYTES'));
        $this->assertSame(PreviewPolicy::MAX_PAGES, $this->constant('MAX_PAGE'));
        $this->assertSame(PreviewPolicy::RENDERER_INSPECT_SECONDS, $this->constant('INSPECT_TIMEOUT_SECONDS'));
        $this->assertSame(PreviewPolicy::RENDERER_RENDER_SECONDS, $this->constant('RENDER_TIMEOUT_SECONDS'));
        $this->assertGreaterThanOrEqual(
            UploadLimits::MAX_ORIGINAL_BYTES,
            $this->constant('MAX_INPUT_BYTES'),
            'an accepted original could not be previewed',
        );
        // @phpstan-ignore method.alreadyNarrowedType (the assertion IS the test — pins the constant ordering)
        $this->assertGreaterThan(
            PreviewPolicy::RENDERER_INSPECT_SECONDS + PreviewPolicy::RENDERER_RENDER_SECONDS,
            PreviewPolicy::ANSWER_TIMEOUT_SECONDS,
            'the API would stop waiting before the renderer may answer',
        );
        $this->assertGreaterThan(
            PreviewPolicy::LOCK_WAIT_SECONDS + PreviewPolicy::ANSWER_TIMEOUT_SECONDS,
            PreviewPolicy::REQUEST_BUDGET_SECONDS,
            'a request that waited for the lock could not then finish its own render',
        );
    }

    #[Test]
    public function everyToolRunIsBoundedInTimeMemoryOutputAndCores(): void
    {
        $server = $this->server();

        foreach (['RLIMIT_CORE', 'RLIMIT_AS', 'RLIMIT_CPU', 'RLIMIT_FSIZE'] as $limit) {
            $this->assertStringContainsString('resource.' . $limit, $server, $limit . ' is not set on the tools');
        }

        $this->assertGreaterThan(0, $this->constant('TOOL_ADDRESS_SPACE_BYTES'));
        $this->assertGreaterThan(0, $this->constant('TOOL_CPU_SECONDS'));
        $this->assertGreaterThan(0, $this->constant('SCALE_TO_PIXELS'), 'a page could be rendered at any size');
        $this->assertGreaterThan(0, $this->constant('MAX_CONCURRENT_RENDERS'));
        $this->assertStringContainsString('preexec_fn=limit_tool', $server);
        $this->assertStringContainsString('timeout=timeout', $server);
    }

    #[Test]
    public function theServerReadsNoEnvironmentAndStartsNoShell(): void
    {
        $server = $this->server();

        foreach (['os.environ', 'getenv', 'shell=True', 'os.system', 'os.popen', 'import http', 'urllib'] as $token) {
            $this->assertStringNotContainsString($token, $server, 'render_server.py must not use ' . $token);
        }

        $this->assertStringContainsString('env={}', $server, 'the tools must be started with an empty environment');
    }

    #[Test]
    public function theImageIsBuiltFromAPinnedBaseAndRunsUnprivilegedWithNoBakedConfiguration(): void
    {
        $dockerfile = $this->file('renderer/Dockerfile');

        $this->assertSame(1, \preg_match_all('/^FROM\s+(\S+)/m', $dockerfile, $from), 'one stage, one base');
        $base = $from[1][0] ?? '';
        $this->assertMatchesRegularExpression('/@sha256:[0-9a-f]{64}$/D', $base, 'the base is pinned by digest');
        $this->assertMatchesRegularExpression('/^USER 10001:10001$/m', $dockerfile);
        $this->assertDoesNotMatchRegularExpression('/^(ENV|ARG)\s/m', $dockerfile, 'nothing is configured by value');
        $this->assertDoesNotMatchRegularExpression('/^\s*(curl|wget)\b/m', $dockerfile);
    }

    #[Test]
    #[DataProvider('provideTheMergedServiceHoldsNothingAndKeepsPlaintextOffPersistentLayersCases')]
    public function theMergedServiceHoldsNothingAndKeepsPlaintextOffPersistentLayers(string $overlay): void
    {
        $renderer = $this->service($overlay, 'renderer');

        $refused = ['environment', 'env_file', 'secrets', 'volumes', 'ports', 'cap_add', 'privileged', 'devices'];

        foreach ($refused as $key) {
            $this->assertArrayNotHasKey($key, $renderer, 'the renderer must declare no ' . $key);
        }

        $this->assertTrue($renderer['read_only'] ?? null, 'the root filesystem is read-only');
        $this->assertSame('10001:10001', Dig::string($renderer, 'user'));
        $this->assertSame('./renderer', Dig::string($renderer, 'build', 'context'));
        $this->assertSame('1g', Dig::string($renderer, 'mem_limit'));
        $this->assertSame(
            Dig::string($renderer, 'mem_limit'),
            Dig::string($renderer, 'memswap_limit'),
            'with swap the container can page plaintext out to disk',
        );
        $this->assertSame(0, Dig::int($renderer, 'ulimits', 'core', 'hard'));
        $this->assertSame(0, Dig::int($renderer, 'ulimits', 'core', 'soft'));
        $this->assertGreaterThan(0, Dig::int($renderer, 'pids_limit'));
        $this->assertSame(
            ['driver' => 'json-file', 'options' => ['max-size' => '10m', 'max-file' => '5']],
            Dig::array($renderer, 'logging'),
            'the renderer log is bounded like every other',
        );

        $work = $this->tmpfsAt(Dig::array($renderer, 'tmpfs'), $this->stringConstant('WORK_DIR'));
        $this->assertNotNull($work, 'the work directory of render_server.py is not a tmpfs of the service');
        $this->assertSame(1, \preg_match('/(?:^|,)size=(\d+)m(?:,|$)/', $work, $size), 'the tmpfs has no size');
        $this->assertGreaterThanOrEqual(
            $this->constant('MAX_CONCURRENT_RENDERS')
                * ($this->constant('MAX_INPUT_BYTES') + $this->constant('MAX_OUTPUT_BYTES')),
            (int) $size[1] * 1_048_576,
            'the work directory cannot hold every concurrent render at its bounds',
        );
        $this->assertStringContainsString('mode=0700', $work);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideTheMergedServiceHoldsNothingAndKeepsPlaintextOffPersistentLayersCases(): iterable
    {
        yield 'dev stack' => ['compose.dev.yaml'];
        yield 'prod stack' => ['compose.prod.yaml'];
    }

    #[Test]
    public function theProductionRendererIsAlwaysStartedConfinedAndReachableOnlyOnTheInternalNetwork(): void
    {
        $renderer = $this->service('compose.prod.yaml', 'renderer');

        $this->assertArrayNotHasKey('profiles', $renderer, 'a profile in production is a renderer nobody started');
        $this->assertSame(['backend'], Dig::array($renderer, 'networks'), 'one network, and it has no route out');
        $this->assertSame(['ALL'], Dig::array($renderer, 'cap_drop'));
        $this->assertContains('no-new-privileges:true', Dig::array($renderer, 'security_opt'));

        $root = RepositoryRoot::path() ?? $this->fail('The root compose files are unreachable (/app/repo bind mount).');
        $networks = Dig::array(Yaml::parseFile($root . '/compose.prod.yaml'), 'networks');
        $this->assertTrue(Dig::value($networks, 'backend', 'internal'), 'backend must stay internal');

        $this->assertContains(
            'backend',
            Dig::array($this->service('compose.prod.yaml', 'php'), 'networks'),
            'php is the caller and must reach the renderer',
        );
    }

    #[Test]
    public function theDevStackGatesTheRendererBehindAProfile(): void
    {
        $this->assertSame(['renderer'], Dig::array($this->service('compose.dev.yaml', 'renderer'), 'profiles'));
    }

    /**
     * @param array<array-key, mixed> $tmpfs
     */
    private function tmpfsAt(array $tmpfs, string $path): ?string
    {
        foreach ($tmpfs as $entry) {
            if (\is_string($entry) && \str_starts_with($entry, $path . ':')) {
                return \substr($entry, \strlen($path) + 1);
            }
        }

        return null;
    }

    private function constant(string $name): int
    {
        $found = \preg_match('/^' . \preg_quote($name, '/') . ' = (\d+)$/m', $this->server(), $matches);
        $this->assertSame(1, $found, $name . ' is not a module-level integer of render_server.py');

        return (int) $matches[1];
    }

    private function stringConstant(string $name): string
    {
        $found = \preg_match('/^' . \preg_quote($name, '/') . ' = "([^"]+)"$/m', $this->server(), $matches);
        $this->assertSame(1, $found, $name . ' is not a module-level string of render_server.py');

        return $matches[1];
    }

    private function server(): string
    {
        return $this->file('renderer/render_server.py');
    }

    private function file(string $relative): string
    {
        $root = RepositoryRoot::path() ?? $this->fail('The repository root is unreachable (/app/repo bind mount).');
        $contents = \file_get_contents($root . '/' . $relative);
        $this->assertIsString($contents, $relative . ' is unreadable');

        return $contents;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function service(string $overlay, string $service): array
    {
        $root = RepositoryRoot::path() ?? $this->fail('The root compose files are unreachable (/app/repo bind mount).');

        return ComposeStackCommands::serviceOf($service, $root . '/compose.yaml', $root . '/' . $overlay);
    }
}

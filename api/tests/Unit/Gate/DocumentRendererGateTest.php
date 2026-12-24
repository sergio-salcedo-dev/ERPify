<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Documents\Document\Domain\Preview\PreviewPolicy;
use Erpify\Documents\Document\Domain\UploadLimits;
use Erpify\Tests\Support\ComposeStackCommands;
use Erpify\Tests\Support\Dig;
use Erpify\Tests\Support\RendererConfinementRules;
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
 * - every tool run sets its resource limits, the last of them the one that forbids it a second process, starts with
 *   an empty environment and has its process group killed on every way out; the server makes itself undumpable, so
 *   a tool running as its own user cannot trace it or open its memory; and a slow sender holds no renderer. These are
 *   read from the CODE of the function that must hold them, with comments and docstrings removed
 *   (`Tests\Support\RendererConfinementRules`), and `DocumentRendererConfinementGateTest` shows that engine going
 *   red when each is taken out;
 * - the server reads no environment and starts no shell;
 * - the image is built FROM a digest-pinned base, runs as its unprivileged user and declares no `ENV` or `ARG`;
 * - the merged service has no environment, env file, secret, volume, published port, added capability or
 *   privilege; a read-only root; a tmpfs work directory; no swap (`memswap_limit` equal to `mem_limit`, literals);
 *   core dumps off; a process ceiling; and the bounded log every service declares;
 * - in every stack it drops every capability, forbids new privileges and joins ONE network, `renderer`, which is
 *   internal and which no service but `php` — the one caller — joins beside it, the rehearsal overlay included; in
 *   production it has no profile, in dev it sits behind the `renderer` profile.
 *
 * What it does not prove: that the deployed container runs this image or that Docker enforces these limits; that
 * poppler honours the resource limits the server sets (`make php.renderer.integration` runs the real
 * one); anything about the Debian packages the image installs, which float within the pinned base; or that a
 * constant read here by name is the one the server's code path uses — the names are matched as module-level
 * assignments, so a bound applied through another variable is invisible.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") each public method is one independent property of the renderer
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
    public function everyToolRunIsConfinedAndTheServerCannotBeTakenOverByOne(): void
    {
        $this->assertSame([], RendererConfinementRules::problemsIn($this->server()));

        $this->assertGreaterThan(0, $this->constant('TOOL_ADDRESS_SPACE_BYTES'));
        $this->assertGreaterThan(0, $this->constant('TOOL_CPU_SECONDS'));
        $this->assertGreaterThan(0, $this->constant('SCALE_TO_PIXELS'), 'a page could be rendered at any size');
        $this->assertGreaterThan(0, $this->constant('RECEIVE_TOTAL_SECONDS'), 'a sender could take for ever');
        $this->assertGreaterThan(0, $this->constant('HEADER_TIMEOUT_SECONDS'));
        $this->assertGreaterThanOrEqual(
            PreviewPolicy::MAX_CONCURRENT_RENDERS,
            $this->constant('MAX_CONCURRENT_RENDERS'),
            'the API would admit more renders than the renderer runs',
        );
        $this->assertGreaterThan(
            $this->constant('MAX_BODIES'),
            $this->constant('MAX_CONNECTIONS'),
            'senders could take every connection and starve the probe',
        );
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
        $this->assertSame(['ALL'], Dig::array($renderer, 'cap_drop'));
        $this->assertContains('no-new-privileges:true', Dig::array($renderer, 'security_opt'));
        $this->assertSame(['renderer'], Dig::array($renderer, 'networks'), 'one network, and it is its own');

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
            $this->constant('MAX_BODIES') * $this->constant('MAX_INPUT_BYTES')
                + $this->constant('MAX_CONCURRENT_RENDERS') * $this->constant('MAX_OUTPUT_BYTES'),
            (int) $size[1] * 1_048_576,
            'the work directory cannot hold every original and every rendered page at their bounds',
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

    /**
     * The renderer's port takes no credential, and a renderer that is taken over must find nothing to reach: so its
     * network holds it and its one caller, in every stack a deployment can run.
     */
    #[Test]
    #[DataProvider('provideTheRenderersNetworkIsInternalAndJoinedByItAndPhpAloneCases')]
    public function theRenderersNetworkIsInternalAndJoinedByItAndPhpAlone(string ...$overlays): void
    {
        $files = $this->stackFiles(...$overlays);

        $this->assertTrue(
            self::rendererNetworkIsInternal($files),
            'the renderer network must be internal: nothing on it has a route out',
        );
        $this->assertSame(['php', 'renderer'], self::rendererNetworkMembers($files));
    }

    /**
     * @return iterable<string, list<string>>
     */
    public static function provideTheRenderersNetworkIsInternalAndJoinedByItAndPhpAloneCases(): iterable
    {
        yield 'dev stack' => ['compose.dev.yaml'];
        yield 'prod stack' => ['compose.prod.yaml'];
        yield 'rehearsal stack' => ['compose.prod.yaml', 'compose.rehearsal.yaml'];
    }

    /**
     * @return list<string>
     */
    private function stackFiles(string ...$overlays): array
    {
        $root = RepositoryRoot::path() ?? $this->fail('The root compose files are unreachable (/app/repo bind mount).');

        return \array_map(
            static fn (string $file): string => $root . '/' . $file,
            \array_values(['compose.yaml', ...$overlays]),
        );
    }

    /**
     * @param list<string> $files
     */
    private static function rendererNetworkIsInternal(array $files): bool
    {
        $internal = false;

        foreach ($files as $file) {
            $internal = self::declaredInternal(Yaml::parseFile($file)) ?? $internal;
        }

        return $internal;
    }

    /**
     * @param list<string> $files
     *
     * @return list<string>
     */
    private static function rendererNetworkMembers(array $files): array
    {
        $members = [];

        foreach ($files as $file) {
            foreach (\array_keys(Dig::array(Yaml::parseFile($file), 'services')) as $service) {
                $definition = ComposeStackCommands::serviceOf((string) $service, ...$files);

                if (self::joinsTheRendererNetwork($definition['networks'] ?? [])) {
                    $members[(string) $service] = (string) $service;
                }
            }
        }

        \sort($members);

        return $members;
    }

    /** Whether a compose file declares the `renderer` network internal; null when it does not declare it. */
    private static function declaredInternal(mixed $compose): ?bool
    {
        $network = \is_array($compose) && \is_array($compose['networks'] ?? null)
            ? ($compose['networks']['renderer'] ?? null)
            : null;
        $internal = \is_array($network) ? ($network['internal'] ?? null) : null;

        return \is_bool($internal) ? $internal : null;
    }

    /** A service's `networks` is a list of names or a map keyed by name. */
    private static function joinsTheRendererNetwork(mixed $networks): bool
    {
        if (!\is_array($networks)) {
            return false;
        }

        return \in_array('renderer', \array_is_list($networks) ? $networks : \array_keys($networks), true);
    }

    #[Test]
    public function theProductionRendererIsAlwaysStartedAndSharesNoNetworkWithTheDatabaseOrTheScanner(): void
    {
        $renderer = $this->service('compose.prod.yaml', 'renderer');

        $this->assertArrayNotHasKey('profiles', $renderer, 'a profile in production is a renderer nobody started');

        foreach (['frontend', 'backend', 'scanner_egress'] as $network) {
            $this->assertNotContains($network, Dig::array($renderer, 'networks'));
        }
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

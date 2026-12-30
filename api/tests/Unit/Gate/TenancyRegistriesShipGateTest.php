<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Shared\Tenancy\Infrastructure\Registry\RegistryIsolationDebts;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The refusal of another organization is read at run time from the three tenancy registries, so the production image
 * has to carry them where the reader looks. An image without them refuses every further organization, which is safe
 * and useless.
 *
 * What a green proves: the three files exist at the api root, no line of `api/.dockerignore` keeps them out of the
 * build context, the production build copies the whole context and the final stage the whole of `/app/api`, and no
 * file under `config/` binds the port or its reader to anything else.
 *
 * What it does not prove: that an image built elsewhere is that one, or that nothing deletes a file after the copy.
 * The patterns are matched as Docker does for the shapes the file uses (`*`, a leading double star, a trailing
 * slash, `!`), and any other shape fails rather than being guessed at.
 *
 * @internal
 */
#[CoversNothing]
final class TenancyRegistriesShipGateTest extends TestCase
{
    #[Test]
    public function everyRegistryIsInTheBuildContext(): void
    {
        $patterns = $this->patterns((string) \file_get_contents($this->apiRoot() . '/.dockerignore'));

        foreach ($this->registries() as $registry) {
            $this->assertFileExists($this->apiRoot() . '/' . $registry);
            $this->assertNull($this->excludedBy($registry, $patterns), $registry . ' would not reach the image');
        }
    }

    /** Without them every database looks migrated, so what is owed to one would not be seen. */
    #[Test]
    public function theMigrationsAreInTheBuildContext(): void
    {
        $patterns = $this->patterns((string) \file_get_contents($this->apiRoot() . '/.dockerignore'));
        $migrations = \glob($this->apiRoot() . '/migrations/*/Version*.php') ?: [];
        $this->assertNotSame([], $migrations);

        $names = \array_map(\basename(...), [...$migrations, ...\array_map(\dirname(...), $migrations)]);

        foreach (['migrations', ...$names] as $name) {
            $this->assertNull($this->excludedBy($name, $patterns), $name . ' would not reach the image');
        }

        $this->assertSame(
            [],
            \array_filter(
                $patterns,
                static fn (string $pattern): bool => \str_starts_with(\ltrim($pattern, '/'), 'migrations/'),
            ),
        );
    }

    #[Test]
    public function theImageCarriesTheWholeOfTheApi(): void
    {
        $dockerfile = (string) \file_get_contents($this->apiRoot() . '/Dockerfile');

        $this->assertMatchesRegularExpression(
            '~^COPY --link --exclude=frankenphp/ \. \./$~m',
            $dockerfile,
            'the build no longer copies the whole context: say how the registries reach it',
        );
        $this->assertMatchesRegularExpression(
            '~^COPY --link --exclude=var --from=frankenphp_prod_builder /app/api /app/api$~m',
            $dockerfile,
            'the image no longer takes the whole of the api: say how the registries reach it',
        );
    }

    #[Test]
    public function nothingBindsTheReaderToAnotherPlace(): void
    {
        $files = [
            ...(array) \glob($this->apiRoot() . '/config/*.{yaml,php}', GLOB_BRACE),
            ...(array) \glob($this->apiRoot() . '/config/*/*.{yaml,php}', GLOB_BRACE),
            ...(array) \glob($this->apiRoot() . '/config/*/*/*.{yaml,php}', GLOB_BRACE),
        ];
        $this->assertContains($this->apiRoot() . '/config/services.yaml', $files);

        foreach ($files as $file) {
            $this->assertStringNotContainsString(
                'IsolationDebts',
                (string) \file_get_contents((string) $file),
                $file . ' configures what refuses another organization',
            );
        }
    }

    #[Test]
    public function aPatternIsMatchedAsDockerMatchesIt(): void
    {
        foreach (['.tenant-entry-points', '.tenant-*', '**/.tenant-*', '**/*points', '*'] as $pattern) {
            $this->assertSame($pattern, $this->excludedBy('.tenant-entry-points', [$pattern]));
        }

        foreach (['tests/', 'tenant-entry-points', '.tenant', '**/*.md'] as $pattern) {
            $this->assertNull($this->excludedBy('.tenant-entry-points', [$pattern]));
        }

        $this->assertNull($this->excludedBy('.tenant-entry-points', ['.tenant-*', '!.tenant-entry-points']));
    }

    /**
     * @return list<string>
     */
    private function registries(): array
    {
        $verdicts = (new ReflectionClass(RegistryIsolationDebts::class))->getConstant('VERDICTS');
        $this->assertIsArray($verdicts);
        $this->assertCount(3, $verdicts);

        return \array_map(\strval(...), \array_keys($verdicts));
    }

    /**
     * @return list<string>
     */
    private function patterns(string $dockerignore): array
    {
        $lines = \array_map(\trim(...), \explode("\n", $dockerignore));

        return \array_values(\array_filter(
            $lines,
            static fn (string $line): bool => '' !== $line && !\str_starts_with($line, '#'),
        ));
    }

    /**
     * The last pattern that decides a file at the root of the context, or null when it ships.
     *
     * @param list<string> $patterns
     */
    private function excludedBy(string $file, array $patterns): ?string
    {
        $decided = null;

        foreach ($patterns as $pattern) {
            $kept = \str_starts_with($pattern, '!');
            $name = \rtrim(\ltrim($pattern, '!/'), '/');
            $name = \str_starts_with($name, '**/') ? \substr($name, 3) : $name;
            $this->assertStringNotContainsString('**', $name, $pattern . ' has a shape this gate does not read');

            // A pattern that still names a directory cannot match a file at the root.
            if (!\str_contains($name, '/') && \fnmatch($name, $file)) {
                $decided = $kept ? null : $pattern;
            }
        }

        return $decided;
    }

    private function apiRoot(): string
    {
        return \dirname(__DIR__, 3);
    }
}

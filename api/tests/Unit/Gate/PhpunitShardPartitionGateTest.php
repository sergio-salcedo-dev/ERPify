<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use DOMDocument;
use DOMElement;
use Erpify\Tests\Support\RepositoryRoot;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Yaml\Yaml;

/**
 * CI runs PHPUnit in shards made of the test suites of `phpunit.dist.xml`, and this pins that together they run
 * every test once.
 *
 * Three hand-written lists have to agree and nothing else compares them: the suites, the matrix of each CI job that
 * runs them, and the coverage reports SonarCloud reads. An entry missing from any of them leaves every job green over
 * fewer tests or less coverage.
 *
 * `make php.lint.phpunit-shards` runs it in the lint job, outside the shards: a suite dropped from the matrix could
 * be the one holding this class.
 *
 * A green proves what the files declare. It does not read the commands of the jobs, so an option that drops tests
 * inside a shard (`--filter`, `--exclude-group`) passes.
 *
 * @internal
 */
#[CoversNothing]
final class PhpunitShardPartitionGateTest extends TestCase
{
    private const string PHPUNIT_CONFIG = 'api/tools/phpunit/phpunit.dist.xml';

    private const string WORKFLOW = '.github/workflows/ci.yml';

    private const string SONAR_CONFIG = 'sonar-project.properties';

    /**
     * What PHPUnit collects from a `<directory>` that names no suffix of its own.
     */
    private const string TEST_FILE_PATTERN = '/(?:Test\.php|\.phpt)$/';

    #[Test]
    public function everyTestFileBelongsToExactlyOneSuite(): void
    {
        $suites = $this->suites();
        $misplaced = [];

        foreach ($this->testFiles() as $file) {
            $owners = \array_keys(\array_filter(
                $suites,
                static fn (array $suite): bool => self::isUnderAnyOf($file, $suite['directory'])
                    && !self::isUnderAnyOf($file, $suite['exclude']),
            ));

            if (1 !== \count($owners)) {
                $misplaced[] = \sprintf('%s: %s', $file, [] === $owners ? 'no suite' : \implode(', ', $owners));
            }
        }

        $this->assertSame(
            [],
            $misplaced,
            \sprintf(
                'Test files that are not in exactly one test suite of %s. CI runs PHPUnit suite by suite, so one in no '
                . "suite never runs and one in two runs twice:\n%s",
                self::PHPUNIT_CONFIG,
                \implode("\n", $misplaced),
            ),
        );
    }

    #[Test]
    public function theStrictShardsRunEverySuiteOnce(): void
    {
        $shards = $this->matrix('api-test', 'suites');

        $this->assertSameMembers(
            $this->suiteNames(),
            \explode(',', \implode(',', $shards)),
            \sprintf('The api-test matrix of %s must name every suite once.', self::WORKFLOW),
        );
    }

    #[Test]
    public function theCoverageShardsRunEverySuiteOnce(): void
    {
        $this->assertSameMembers(
            $this->suiteNames(),
            $this->matrix('api-coverage', 'suite'),
            \sprintf('The api-coverage matrix of %s must name every suite once.', self::WORKFLOW),
        );
    }

    #[Test]
    public function sonarReadsTheReportOfEverySuite(): void
    {
        $matched = \preg_match(
            '/^sonar\.php\.coverage\.reportPaths=(.+)$/m',
            $this->read(self::SONAR_CONFIG),
            $matches,
        );
        $this->assertSame(1, $matched, \sprintf('%s names no PHP coverage report.', self::SONAR_CONFIG));

        $this->assertSameMembers(
            \array_map(
                static fn (string $report): string => \sprintf('api/var/coverage/%s-clover.xml', $report),
                [...$this->suiteNames(), 'behat'],
            ),
            \explode(',', \trim($matches[1])),
            \sprintf("%s must read the report of every suite, and Behat's.", self::SONAR_CONFIG),
        );
    }

    /**
     * The directories each suite takes and leaves out, relative to `api/`.
     *
     * @return non-empty-array<string, array{directory: list<string>, exclude: list<string>}>
     */
    private function suites(): array
    {
        $document = new DOMDocument();
        $this->assertTrue($document->loadXML($this->read(self::PHPUNIT_CONFIG)));

        $suites = [];

        foreach ($document->getElementsByTagName('testsuite') as $element) {
            $suite = ['directory' => [], 'exclude' => []];

            foreach ($element->childNodes as $rule) {
                if (!$rule instanceof DOMElement) {
                    continue;
                }

                // A suffix, a prefix, a group or a single file would select on something this gate does not read.
                $this->assertContains($rule->tagName, ['directory', 'exclude'], 'Suites are made of directories only.');
                $this->assertCount(0, $rule->attributes, 'A suite takes a directory whole.');

                $suite[$rule->tagName][] = $this->directory($rule->textContent);
            }

            $suites[$element->getAttribute('name')] = $suite;
        }

        $this->assertNotEmpty($suites, \sprintf('%s declares no test suite.', self::PHPUNIT_CONFIG));

        return $suites;
    }

    /**
     * @return list<string>
     */
    private function suiteNames(): array
    {
        return \array_keys($this->suites());
    }

    /**
     * PHPUnit ignores an `<exclude>` that names nothing, so a renamed directory would leave it behind in silence.
     */
    private function directory(string $relativeToConfig): string
    {
        $path = \str_replace('../../', '', \trim($relativeToConfig));
        $this->assertDirectoryExists($this->root() . '/api/' . $path);

        return $path;
    }

    /**
     * @return list<string>
     */
    private function matrix(string $job, string $key): array
    {
        $node = Yaml::parse($this->read(self::WORKFLOW));

        foreach (['jobs', $job, 'strategy', 'matrix'] as $step) {
            $node = \is_array($node) ? $node[$step] ?? null : null;
        }

        $this->assertIsArray($node, \sprintf('%s: the %s job has no matrix.', self::WORKFLOW, $job));

        // `include` and `exclude` would change the shards behind the list.
        $this->assertSame([$key], \array_keys($node), \sprintf('%s: the %s matrix is one list.', self::WORKFLOW, $job));

        $shards = $node[$key] ?? null;
        $this->assertIsArray($shards);
        $this->assertContainsOnlyString($shards);

        return \array_values($shards);
    }

    /**
     * @return non-empty-list<string>
     */
    private function testFiles(): array
    {
        $apiRoot = $this->root() . '/api/';
        $files = [];

        $tree = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($apiRoot . 'tests', FilesystemIterator::SKIP_DOTS),
        );

        foreach ($tree as $file) {
            if ($file instanceof SplFileInfo && 1 === \preg_match(self::TEST_FILE_PATTERN, $file->getFilename())) {
                $files[] = \substr($file->getPathname(), \strlen($apiRoot));
            }
        }

        $this->assertContains('tests/Unit/Gate/' . \basename(__FILE__), $files, 'The sweep does not reach the tests.');

        return $files;
    }

    /**
     * @param list<string> $directories
     */
    private static function isUnderAnyOf(string $file, array $directories): bool
    {
        return \array_any(
            $directories,
            static fn (string $directory): bool => \str_starts_with($file, $directory . '/'),
        );
    }

    /**
     * @param list<string> $expected
     * @param list<string> $actual
     */
    private function assertSameMembers(array $expected, array $actual, string $message): void
    {
        \sort($expected);
        \sort($actual);

        $this->assertSame($expected, $actual, $message);
    }

    private function read(string $path): string
    {
        $contents = \file_get_contents($this->root() . '/' . $path);
        $this->assertIsString($contents, \sprintf('%s is not readable.', $path));

        return $contents;
    }

    private function root(): string
    {
        $root = RepositoryRoot::path();
        $this->assertIsString($root, 'The repository root is not reachable: compose.dev.yaml mounts it at /app/repo.');

        return $root;
    }
}

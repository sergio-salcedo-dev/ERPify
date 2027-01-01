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
 * What keeps a lane of `.github/dependabot.yaml` from being down in silence: the spelling that breaks the docker one,
 * and what `tools/supply-chain/dependabot-lanes.sh` concludes from the runs GitHub lists, with a fake `gh` on PATH.
 *
 * A green does not prove that GitHub still names its runs this way: a list with no lane in it is no verdict, in the
 * daily run.
 *
 * @internal
 */
#[CoversNothing]
final class DependabotLanesGateTest extends TestCase
{
    private const string DOCKER = 'docker in /api, /pwa - Update #1';

    private string $directory = '';

    #[Override]
    protected function setUp(): void
    {
        $this->directory = \sys_get_temp_dir() . '/dependabot-lanes-' . \bin2hex(\random_bytes(6));
        \mkdir($this->directory);
        \file_put_contents($this->directory . '/gh', "#!/bin/sh\ncat \"\${0%/*}/answer\"\n");
        \chmod($this->directory . '/gh', 0o755);
    }

    #[Override]
    protected function tearDown(): void
    {
        foreach (['gh', 'answer'] as $name) {
            if (\is_file($this->directory . '/' . $name)) {
                \unlink($this->directory . '/' . $name);
            }
        }

        \rmdir($this->directory);
    }

    /**
     * @param list<array{string, string, string}> $runs
     */
    #[Test]
    #[DataProvider('provideTheVerdictFollowsTheLastRunOfEachLaneCases')]
    public function theVerdictFollowsTheLastRunOfEachLane(array $runs, int $verdict, string $says): void
    {
        [$exit, $output] = $this->read((string) \json_encode([[
            'workflow_runs' => \array_map(static fn (array $run): array => [
                'path' => 'dynamic/dependabot/dependabot-updates',
                'name' => $run[0],
                'created_at' => $run[1],
                'conclusion' => $run[2],
                'html_url' => 'https://x.test/' . $run[1],
            ], $runs),
        ]]));

        $this->assertSame($verdict, $exit, $output);
        $this->assertStringContainsString($says, $output);
    }

    /**
     * @return iterable<string, array{list<array{string, string, string}>, int, string}>
     */
    public static function provideTheVerdictFollowsTheLastRunOfEachLaneCases(): iterable
    {
        $npm = ['npm_and_yarn in /pwa - Update #2', '2026-01-02', 'success'];

        yield 'every lane well' => [[[self::DOCKER, '2026-01-02', 'success'], $npm], 0, '✓'];

        yield 'one failed' => [
            [$npm, [self::DOCKER, '2026-01-02', 'failure']],
            1,
            '✗ docker in /api, /pwa: failure https://x.test/2026-01-02',
        ];

        yield 'failed, then well' => [
            [[self::DOCKER, '2026-01-03', 'success'], [self::DOCKER, '2026-01-02', 'failure']],
            0,
            '✓',
        ];

        yield 'well, then timed out' => [
            [[self::DOCKER, '2026-01-02', 'success'], [self::DOCKER, '2026-01-03', 'timed_out']],
            1,
            'timed_out',
        ];

        yield 'failed, then cancelled' => [
            [[self::DOCKER, '2026-01-02', 'failure'], [self::DOCKER, '2026-01-03', 'cancelled']],
            1,
            'docker in /api, /pwa: failure',
        ];

        yield 'failed, then well under another list of directories' => [
            [
                [self::DOCKER, '2026-01-02', 'failure'],
                ['docker in /api, /pwa, /renderer - Update #4', '2026-01-03', 'success'],
            ],
            0,
            '✓',
        ];

        yield 'one that is about a single pull request' => [
            [$npm, ['docker in /pwa for node - Update #3', '2026-01-02', 'failure']],
            0,
            '✓',
        ];

        yield 'no lane at all' => [[], 2, 'NO VERDICT'];
    }

    #[Test]
    public function anAnswerThatIsNoneIsNoVerdict(): void
    {
        [$exit, $output] = $this->read('');

        $this->assertSame(2, $exit, $output);
        $this->assertStringContainsString('NO VERDICT', $output);
    }

    #[Test]
    public function eachEcosystemHasOneLane(): void
    {
        $contents = \file_get_contents($this->root() . '/.github/dependabot.yaml');
        $this->assertIsString($contents);

        $this->assertGreaterThan(0, \preg_match_all('/^\s*- package-ecosystem: (\S+)/m', $contents, $lanes));
        $this->assertSame(\array_unique($lanes[1]), $lanes[1], 'dependabot-lanes.sh reads two lanes of one as one');
    }

    #[Test]
    public function theDailyAuditReadsTheLanes(): void
    {
        $workflow = \file_get_contents($this->root() . '/.github/workflows/dependency-audit.yml');
        $this->assertIsString($workflow);

        $this->assertMatchesRegularExpression('#^\s+run: tools/supply-chain/dependabot-lanes\.sh#m', $workflow);
        $this->assertMatchesRegularExpression('/^\s+actions: read$/m', $workflow);
    }

    #[Test]
    #[DataProvider('provideAPinnedImageKeepsItsTagCases')]
    public function aPinnedImageKeepsItsTag(string $dockerfile): void
    {
        $contents = \file_get_contents($this->root() . '/' . $dockerfile);
        $this->assertIsString($contents);

        $pins = \preg_match_all('/^FROM\s+(?:--\S+\s+)*(\S+)@sha256:/mi', $contents, $images);

        $this->assertGreaterThan(0, $pins, 'no pinned image found: the expression no longer reads this file');
        $this->assertSame(
            [],
            \preg_grep('/:[\w.-]+$/D', $images[1], PREG_GREP_INVERT),
            'a digest without its tag: .github/dependabot.yaml says what that does to the lane',
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAPinnedImageKeepsItsTagCases(): iterable
    {
        foreach (['api', 'pwa', 'renderer'] as $directory) {
            yield $directory => [$directory . '/Dockerfile'];
        }
    }

    /**
     * @return array{int|null, string}
     */
    private function read(string $answer): array
    {
        \file_put_contents($this->directory . '/answer', $answer);

        $process = new Process(['bash', $this->root() . '/tools/supply-chain/dependabot-lanes.sh'], env: [
            'PATH' => $this->directory . ':' . (\getenv('PATH') ?: '/usr/bin:/bin'),
            'GH_REPO' => 'acme/app',
        ]);
        $process->run();

        return [$process->getExitCode(), $process->getOutput() . $process->getErrorOutput()];
    }

    private function root(): string
    {
        $root = RepositoryRoot::path();
        $this->assertNotNull($root, 'The repository root is unreachable (/app/repo bind mount).');

        return $root;
    }
}

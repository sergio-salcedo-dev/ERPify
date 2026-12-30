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
 * What `tools/supply-chain/audit-lock.sh` concludes from what a registry client answers, with a fake `docker` on PATH.
 *
 * The answers are cut from real ones of Composer 2.11.4 and npm 11. A green proves neither that the clients still
 * answer in that shape, nor that a registry knows an advisory: `make deps.audit` against the network does.
 *
 * @internal
 */
#[CoversNothing]
final class DependencyAuditGateTest extends TestCase
{
    private const int PASS = 0;

    private const int FINDING = 1;

    private const int NO_VERDICT = 2;

    private const string FAKE_DOCKER = <<<'SH'
        #!/usr/bin/env bash
        echo call >> "$FAKE_DIRECTORY/calls"
        [[ -z "${FAKE_HANGS:-}" ]] || exec /bin/sleep 30
        cat "$FAKE_DIRECTORY/answer"
        exit "$FAKE_EXIT"
        SH;

    private string $directory = '';

    #[Override]
    protected function setUp(): void
    {
        $this->directory = \sys_get_temp_dir() . '/dependency-audit-' . \bin2hex(\random_bytes(6));
        \mkdir($this->directory);

        foreach (['docker' => self::FAKE_DOCKER, 'sleep' => "#!/bin/sh\n"] as $name => $body) {
            \file_put_contents($this->directory . '/' . $name, $body);
            \chmod($this->directory . '/' . $name, 0o755);
        }
    }

    #[Override]
    protected function tearDown(): void
    {
        foreach (['docker', 'sleep', 'answer', 'calls'] as $name) {
            if (\is_file($this->directory . '/' . $name)) {
                \unlink($this->directory . '/' . $name);
            }
        }

        \rmdir($this->directory);
    }

    #[Test]
    #[DataProvider('provideWhatComposerAnswersCases')]
    #[DataProvider('provideWhatNpmAnswersCases')]
    #[DataProvider('provideAnAnswerThatIsNoneCases')]
    public function theVerdictFollowsTheAnswer(
        string $client,
        string $answer,
        int $clientExit,
        int $verdict,
        string $says,
    ): void {
        [$exit, $output] = $this->audit($client, $answer, $clientExit);

        $this->assertSame($verdict, $exit, $output);
        $this->assertStringContainsString($says, $output);
        $this->assertSame(self::NO_VERDICT === $verdict, \str_contains($output, 'NO VERDICT'), $output);
    }

    /**
     * @return iterable<string, array{string, string, int, int, string}>
     */
    public static function provideWhatComposerAnswersCases(): iterable
    {
        yield 'composer: nothing found' => ['composer', self::composer(), 0, self::PASS, '✓'];

        yield 'composer: an advisory' => [
            'composer',
            self::composer(advisories: self::advisory('high', 'A title')),
            1,
            self::FINDING,
            '✗ acme/mail high https://x.test/1 A title',
        ];

        yield 'composer: an advisory nobody rated' => [
            'composer',
            self::composer(advisories: self::advisory(null, 'A title')),
            1,
            self::FINDING,
            '✗ acme/mail unrated',
        ];

        yield 'composer: a package on the malware list, with no advisory' => [
            'composer',
            self::composer(filter: ['acme/mail' => [[
                'packageName' => 'acme/mail',
                'listName' => 'malware',
                'url' => 'https://x.test/m',
                'reason' => 'steals tokens',
            ]]]),
            1,
            self::FINDING,
            '✗ acme/mail on the malware list https://x.test/m steals tokens',
        ];

        yield 'composer: an ignored advisory is said, with its reason' => [
            'composer',
            self::composer(extra: ['ignored-advisories' => self::advisory('low', 'A title', 'not called')]),
            0,
            self::PASS,
            '· ignored (not called): acme/mail low https://x.test/1 A title',
        ];
    }

    /**
     * @return iterable<string, array{string, string, int, int, string}>
     */
    public static function provideWhatNpmAnswersCases(): iterable
    {
        yield 'npm: nothing found' => ['npm', self::npm(), 0, self::PASS, '✓'];

        yield 'npm: a moderate one with a fix in range' => [
            'npm',
            self::npm(self::vulnerability('moderate', true)),
            1,
            self::FINDING,
            '✗ glob moderate https://x.test/2 A title',
        ];

        yield 'npm: a moderate one of a package pinned exactly, with a fix' => [
            'npm',
            self::npm(self::vulnerability(
                'moderate',
                ['name' => 'glob', 'version' => '1.0.1', 'isSemVerMajor' => false],
            )),
            1,
            self::FINDING,
            '✗ glob moderate',
        ];

        yield 'npm: a moderate one whose fix is a major' => [
            'npm',
            self::npm(self::vulnerability(
                'moderate',
                ['name' => 'glob', 'version' => '2.0.0', 'isSemVerMajor' => true],
            )),
            1,
            self::PASS,
            '· no fix in range, below HIGH: glob moderate',
        ];

        yield 'npm: a moderate one npm would fix by moving another package' => [
            'npm',
            self::npm(self::vulnerability(
                'moderate',
                ['name' => 'tool', 'version' => '0.9.0', 'isSemVerMajor' => false],
            )),
            1,
            self::PASS,
            '· no fix in range, below HIGH: glob moderate',
        ];

        yield 'npm: a moderate one without a fix' => [
            'npm',
            self::npm(self::vulnerability('moderate', false)),
            1,
            self::PASS,
            '· no fix in range, below HIGH: glob moderate',
        ];

        yield 'npm: a high one without a fix' => [
            'npm',
            self::npm(self::vulnerability('high', false)),
            1,
            self::FINDING,
            '✗ glob high',
        ];

        yield 'npm: one nobody rated, without a fix' => [
            'npm',
            self::npm(self::vulnerability(null, false)),
            1,
            self::FINDING,
            '✗ glob unrated',
        ];
    }

    /**
     * @return iterable<string, array{string, string, int, int, string}>
     */
    public static function provideAnAnswerThatIsNoneCases(): iterable
    {
        yield 'composer: an answer that does not say what the filter found' => [
            'composer',
            '{"advisories": []}',
            0,
            self::NO_VERDICT,
            'api/composer.lock',
        ];

        yield 'composer: a repository that could not be reached' => [
            'composer',
            self::composer(extra: ['unreachable-repositories' => ['https://repo.packagist.org']]),
            0,
            self::NO_VERDICT,
            'api/composer.lock',
        ];

        yield 'composer: a failure that names only what is ignored' => [
            'composer',
            self::composer(extra: ['ignored-advisories' => self::advisory('low', 'A title', 'not called')]),
            1,
            self::NO_VERDICT,
            'NO VERDICT',
        ];

        yield 'npm: a tree of no packages' => [
            'npm',
            self::npm(packages: 0),
            0,
            self::NO_VERDICT,
            'pwa/package-lock.json',
        ];

        yield 'npm: an answer without its counters' => [
            'npm',
            '{"auditReportVersion": 2, "vulnerabilities": {}}',
            0,
            self::NO_VERDICT,
            'pwa/package-lock.json',
        ];

        yield 'npm: vulnerabilities that are no object' => [
            'npm',
            '{"auditReportVersion": 2, "vulnerabilities": [], "metadata": {"vulnerabilities": {"total": 0},'
                . ' "dependencies": {"total": 9}}}',
            0,
            self::NO_VERDICT,
            'pwa/package-lock.json',
        ];

        foreach (['composer' => self::composer(), 'npm' => self::npm()] as $client => $clean) {
            yield $client . ': no output' => [$client, '', 0, self::NO_VERDICT, 'NO VERDICT'];

            yield $client . ': a failure that found nothing' => [$client, $clean, 1, self::NO_VERDICT, 'NO VERDICT'];
        }
    }

    #[Test]
    public function aTitleCannotEndTheBlockItIsReportedIn(): void
    {
        [$exit, $output] = $this->audit(
            'composer',
            self::composer(advisories: self::advisory('high', "one\n```\n\e[2J@everyone")),
            1,
        );

        $this->assertSame(self::FINDING, $exit, $output);
        $this->assertStringNotContainsString('`', $output);
        $this->assertStringNotContainsString("\e", $output);
        $this->assertStringContainsString('one     ', $output, 'the title stays on its line');
    }

    #[Test]
    public function noAnswerIsAskedForThreeTimes(): void
    {
        $this->audit('npm', '', 1);

        $this->assertSame("call\ncall\ncall\n", \file_get_contents($this->directory . '/calls'));
    }

    #[Test]
    public function aClientThatHangsIsNoVerdict(): void
    {
        [$exit, $output] = $this->audit('npm', self::npm(), 0, ['FAKE_HANGS' => '1', 'AUDIT_TIMEOUT' => '0.2']);

        $this->assertSame(self::NO_VERDICT, $exit, $output);
    }

    /**
     * @param array<string, string> $environment
     *
     * @return array{int|null, string}
     */
    private function audit(string $client, string $answer, int $clientExit, array $environment = []): array
    {
        $root = RepositoryRoot::path();
        $this->assertNotNull($root, 'The repository root is unreachable (/app/repo bind mount).');

        \file_put_contents($this->directory . '/answer', $answer);

        $process = new Process(
            ['bash', $root . '/tools/supply-chain/audit-lock.sh', $client],
            env: [
                'PATH' => $this->directory . ':' . (\getenv('PATH') ?: '/usr/bin:/bin'),
                'FAKE_DIRECTORY' => $this->directory,
                'FAKE_EXIT' => (string) $clientExit,
                ...$environment,
            ],
        );
        $process->run();

        return [$process->getExitCode(), $process->getOutput() . $process->getErrorOutput()];
    }

    /**
     * @param array<string, mixed> $advisories
     * @param array<string, mixed> $filter
     * @param array<string, mixed> $extra
     */
    private static function composer(array $advisories = [], array $filter = [], array $extra = []): string
    {
        return (string) \json_encode(
            ['advisories' => $advisories, ...$extra, 'abandoned' => [], 'filter' => $filter, 'cooldown' => []],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function advisory(?string $severity, string $title, ?string $ignoreReason = null): array
    {
        return ['acme/mail' => [[
            'packageName' => 'acme/mail',
            'title' => $title,
            'link' => 'https://x.test/1',
            'severity' => $severity,
            'ignoreReason' => $ignoreReason,
        ]]];
    }

    /**
     * @param array<string, mixed>|null $vulnerability
     */
    private static function npm(?array $vulnerability = null, int $packages = 9): string
    {
        return (string) \json_encode([
            'auditReportVersion' => 2,
            'vulnerabilities' => null === $vulnerability
                ? (object) []
                : ['glob' => $vulnerability, 'tool' => [...$vulnerability, 'name' => 'tool', 'via' => ['glob']]],
            'metadata' => [
                'vulnerabilities' => ['total' => null === $vulnerability ? 0 : 2],
                'dependencies' => ['total' => $packages],
            ],
        ]);
    }

    /**
     * @param array<string, mixed>|bool $fixAvailable
     *
     * @return array<string, mixed>
     */
    private static function vulnerability(?string $severity, array|bool $fixAvailable): array
    {
        return [
            'name' => 'glob',
            'severity' => $severity,
            'via' => [['name' => 'glob', 'title' => 'A title', 'url' => 'https://x.test/2', 'severity' => $severity]],
            'fixAvailable' => $fixAvailable,
        ];
    }
}

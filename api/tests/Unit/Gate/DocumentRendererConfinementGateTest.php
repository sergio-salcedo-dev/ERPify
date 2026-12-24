<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Tests\Support\RendererConfinementRules;
use Erpify\Tests\Support\RepositoryRoot;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The engine `DocumentRendererGateTest` trusts for the renderer's confinement, driven with planted removals: each
 * control of `renderer/render_server.py` is turned into a comment of itself — the words stay in the file — and the
 * engine must report it. A gate that matched the words would stay green over every one of these.
 *
 * What it does not prove: that a control spelled this way works (`make php.renderer.integration` and the
 * measurement recorded with the story do), or that a control this list does not name is held.
 *
 * @internal
 */
#[CoversNothing]
final class DocumentRendererConfinementGateTest extends TestCase
{
    #[Test]
    public function theServerAsCommittedHoldsEveryControl(): void
    {
        $this->assertSame([], RendererConfinementRules::problemsIn($this->server()));
    }

    #[Test]
    #[DataProvider('provideAControlThatSurvivesOnlyInACommentIsReportedCases')]
    public function aControlThatSurvivesOnlyInACommentIsReported(string $control, string $named): void
    {
        $server = $this->server();
        $this->assertStringContainsString($control, $server, 'the planted removal would remove nothing');
        $planted = \str_replace($control, 'pass  # ' . \strtr($control, "\n", ' '), $server);

        $problems = RendererConfinementRules::problemsIn($planted);

        $this->assertNotSame([], $problems, 'removing "' . $control . '" went unnoticed');
        $this->assertStringContainsString($named, \implode("\n", $problems));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideAControlThatSurvivesOnlyInACommentIsReportedCases(): iterable
    {
        yield 'the process bound' => ['resource.setrlimit(resource.RLIMIT_NPROC, (0, 0))', 'RLIMIT_NPROC'];
        yield 'the memory bound' => ['resource.setrlimit(resource.RLIMIT_AS, (', 'RLIMIT_AS'];
        yield 'the CPU bound' => ['resource.setrlimit(resource.RLIMIT_CPU, (', 'RLIMIT_CPU'];
        yield 'the output bound' => ['resource.setrlimit(resource.RLIMIT_FSIZE, (', 'RLIMIT_FSIZE'];
        yield 'the core bound of a tool' => [
            "def limit_tool():\n    resource.setrlimit(resource.RLIMIT_CORE, (",
            'RLIMIT_CORE',
        ];
        yield 'the limits themselves' => ['preexec_fn=limit_tool,', 'limit_tool'];
        yield 'the empty environment' => ['env={},', 'environment'];
        yield 'the undumpable server' => ['.prctl(PR_SET_DUMPABLE, 0, 0, 0, 0)', 'undumpable'];
        yield 'the kill on every way out' => [
            "finally:\n        timer.cancel()\n        kill_group(process)",
            'killed',
        ];
        yield 'the renderer taken only after the commit' => ['render_slots.acquire(blocking=False)', 'commit'];
    }

    private function server(): string
    {
        $root = RepositoryRoot::path() ?? $this->fail('The repository root is unreachable (/app/repo bind mount).');
        $contents = \file_get_contents($root . '/renderer/render_server.py');
        $this->assertIsString($contents, 'renderer/render_server.py is unreadable');

        return $contents;
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

/**
 * What `renderer/render_server.py` must hold for a taken-over poppler process to stay where it is, read from the
 * CODE of the function that must hold each control: comments and docstrings are removed first, so a control that
 * survives only as a sentence about itself is reported missing. A text reading of Python, not a parse: it finds a
 * module-level `def` and the lines indented under it, and a control moved into a helper or spelled another way
 * reads as missing, which fails closed.
 */
final class RendererConfinementRules
{
    /**
     * Function => code it must contain => what is wrong without it.
     *
     * @var array<string, array<string, string>>
     */
    private const array REQUIRED = [
        'limit_tool' => [
            'resource.setrlimit(resource.RLIMIT_CORE, (' => 'RLIMIT_CORE is not set on the tools',
            'resource.setrlimit(resource.RLIMIT_AS, (' => 'RLIMIT_AS is not set on the tools',
            'resource.setrlimit(resource.RLIMIT_CPU, (' => 'RLIMIT_CPU is not set on the tools',
            'resource.setrlimit(resource.RLIMIT_FSIZE, (' => 'RLIMIT_FSIZE is not set on the tools',
            'resource.setrlimit(resource.RLIMIT_NPROC, (0, 0))' => 'RLIMIT_NPROC is not zero on the tools',
        ],
        'run_tool' => [
            'preexec_fn=limit_tool' => 'the tools are not started under limit_tool',
            'env={}' => 'the tools are not started with an empty environment',
        ],
        'main' => [
            '.prctl(PR_SET_DUMPABLE, 0, 0, 0, 0)' => 'the server does not make itself undumpable',
        ],
    ];

    private const string KILL_ON_EVERY_WAY_OUT = '/\n    finally:\n(?: {8}.*\n)*? {8}kill_group\(process\)\n/';

    private function __construct()
    {
    }

    /**
     * @return list<string>
     */
    public static function problemsIn(string $server): array
    {
        $code = self::withoutCommentsAndDocstrings($server);
        $problems = [];

        foreach (self::REQUIRED as $function => $controls) {
            $body = self::bodyOf($code, $function);

            foreach ($controls as $needle => $problem) {
                if (!\str_contains($body, $needle)) {
                    $problems[] = $problem;
                }
            }
        }

        if (1 !== \preg_match(self::KILL_ON_EVERY_WAY_OUT, self::bodyOf($code, 'run_tool'))) {
            $problems[] = "the tool's process group is not killed on every way out of run_tool";
        }

        if (!self::takesARendererOnlyAfterTheCommit(self::bodyOf($code, 'serve_render'))) {
            $problems[] = 'a renderer is taken before the original and its commit byte have arrived';
        }

        return $problems;
    }

    private static function takesARendererOnlyAfterTheCommit(string $body): bool
    {
        $commit = \strpos($body, 'receive_exactly(connection, 1, deadline) != COMMIT');
        $slot = \strpos($body, 'render_slots.acquire(blocking=False)');

        return false !== $commit && false !== $slot && $slot > $commit;
    }

    private static function withoutCommentsAndDocstrings(string $python): string
    {
        $withoutDocstrings = (string) \preg_replace('/"""[\s\S]*?"""/', '""', $python);

        return (string) \preg_replace('/(^|\s)#.*$/m', '$1', $withoutDocstrings);
    }

    /** The body of a module-level function: everything indented under its `def`, up to the next unindented line. */
    private static function bodyOf(string $python, string $function): string
    {
        $found = \preg_match(
            '/^def ' . \preg_quote($function, '/') . '\(.*\):\n((?:(?: {4}.*)?\n)+)/m',
            $python,
            $matches,
        );

        return 1 === $found ? $matches[1] : '';
    }
}

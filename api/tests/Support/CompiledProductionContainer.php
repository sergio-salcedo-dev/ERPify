<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * The production container of THIS source tree, for the gates that read what production compiles.
 *
 * A non-debug kernel never checks its compiled container for freshness, so a console booted over one that `var/cache`
 * kept from another tree dies with an `ArgumentCountError` as soon as a constructor differs, and a gate reading the
 * dumped factories judges that other tree without any error at all. The build directory is therefore a new one per
 * PHPUnit process, which nothing earlier filled and no parallel target clears.
 *
 * @internal test support
 */
final class CompiledProductionContainer
{
    private static ?self $compiled = null;

    /**
     * @param array<array-key, mixed> $parameters
     */
    private function __construct(
        public readonly string $directory,
        public readonly array $parameters,
    ) {
    }

    /**
     * Compiled once per process: every reader asks about the same source.
     */
    public static function ofThisSource(): self
    {
        return self::$compiled ??= self::compile();
    }

    private static function compile(): self
    {
        $filesystem = new Filesystem();
        $root = \sys_get_temp_dir() . '/erpify-prod-container-' . \bin2hex(\random_bytes(8));
        $filesystem->mkdir($root, 0o700);
        \register_shutdown_function(static fn () => $filesystem->remove($root));

        $process = new Process(
            ['php', 'bin/console', 'debug:container', '--parameters', '--format=json', '--no-interaction'],
            \dirname(__DIR__, 2),
            ['APP_ENV' => 'prod', 'APP_DEBUG' => '0', 'APP_BUILD_DIR' => $root],
        );
        $process->mustRun();

        $parameters = \json_decode($process->getOutput(), true);
        $directory = $root . '/prod';

        // A kernel that stopped honouring APP_BUILD_DIR would fall back to a shared cache and answer for another tree.
        if (!\is_array($parameters) || $directory !== ($parameters['kernel.build_dir'] ?? null)) {
            throw new RuntimeException('The production kernel did not compile into the directory it was given.');
        }

        return new self($directory, $parameters);
    }
}

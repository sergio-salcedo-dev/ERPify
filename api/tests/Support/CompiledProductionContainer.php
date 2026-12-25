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
 * The CACHE directory stays the shared one, because `Erpify\Kernel::getCacheDir()` does not read `APP_CACHE_DIR`. What
 * the compilation writes there is the translation catalogues, under names derived from their content; the container, its
 * parameters and the router all come from the build directory.
 *
 * @internal test support
 */
final class CompiledProductionContainer
{
    /** Two seconds alone, and Process gives up at 60 by default: this one runs beside the whole lint sweep. */
    private const int TIMEOUT_SECONDS = 300;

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
            timeout: self::TIMEOUT_SECONDS,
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

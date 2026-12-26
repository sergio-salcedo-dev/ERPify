<?php

declare(strict_types=1);

namespace Erpify\Shared\Http\Infrastructure\Upload;

use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

use const PHP_SAPI;

/**
 * Wall-clock under FrankenPHP's threads, blocked reads included, and inert on the CLI where a limit armed by a test or
 * a console command would outlive it and cut the process short.
 */
#[AsAlias(RequestTimeLimit::class)]
final readonly class PhpRequestTimeLimit implements RequestTimeLimit
{
    #[Override]
    public function arm(int $seconds): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }

        \set_time_limit($seconds);
    }

    #[Override]
    public function restore(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }

        \ini_restore('max_execution_time');
    }
}

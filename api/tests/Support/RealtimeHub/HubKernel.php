<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\RealtimeHub;

use Erpify\Kernel;
use Override;

/** The application in `prod`, compiled apart from the checkout's own cache. */
final class HubKernel extends Kernel
{
    public const string CACHE_DIR = 'REALTIME_HUB_CACHE_DIR';

    #[Override]
    public function getCacheDir(): string
    {
        return (string) \getenv(self::CACHE_DIR);
    }

    #[Override]
    public function getLogDir(): string
    {
        return $this->getCacheDir() . '/log';
    }

    #[Override]
    public function getProjectDir(): string
    {
        return \dirname(__DIR__, 3);
    }
}

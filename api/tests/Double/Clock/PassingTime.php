<?php

declare(strict_types=1);

namespace Erpify\Tests\Double\Clock;

use Erpify\Shared\Clock\Domain\SystemClock;
use Symfony\Component\Clock\Clock as SymfonyClockFacade;
use Symfony\Component\Clock\MockClock;

/**
 * Lets time pass on both of the application's time sources at once, as it would while a slow dependency answers.
 */
final class PassingTime
{
    private function __construct()
    {
    }

    public static function by(int $seconds): void
    {
        $later = SymfonyClockFacade::get()->now()->modify(\sprintf('+%d seconds', $seconds));
        SymfonyClockFacade::set(new MockClock($later));
        SystemClock::set(new FixedClock($later));
    }
}

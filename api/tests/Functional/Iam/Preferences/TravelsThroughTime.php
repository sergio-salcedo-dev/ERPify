<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Preferences;

use DateInterval;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Support\PHPUnit\FreezeSystemClockExtension;
use Symfony\Component\Clock\Clock as SymfonyClockFacade;
use Symfony\Component\Clock\MockClock;

/**
 * Moves both of the application's time sources together: the container's clock reads Symfony's global one and
 * an aggregate stamp reads the ambient one. A test that travels calls {@see self::returnToTheSuiteInstant()}
 * from its `tearDown()`.
 */
trait TravelsThroughTime
{
    private function travel(string $interval): void
    {
        $later = SystemClock::now()->add(new DateInterval($interval));

        SystemClock::set(new FixedClock($later));
        SymfonyClockFacade::set(new MockClock($later));
    }

    private function returnToTheSuiteInstant(): void
    {
        FreezeSystemClockExtension::pin();
    }
}

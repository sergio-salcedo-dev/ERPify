<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Preferences\Domain;

use Erpify\Iam\Preferences\Domain\Enum\Theme;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(Theme::class)]
final class ThemeTest extends TestCase
{
    public function testThePersonWhoNeverChoseFollowsTheirDevice(): void
    {
        $this->assertSame(Theme::SYSTEM, Theme::default());
    }

    public function testTheWireValuesAreTheOnesTheClientApplies(): void
    {
        $this->assertSame(['light', 'dark', 'system'], Theme::values());
    }
}

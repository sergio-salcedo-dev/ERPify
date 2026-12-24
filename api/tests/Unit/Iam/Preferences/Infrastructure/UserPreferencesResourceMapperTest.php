<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Preferences\Infrastructure;

use Erpify\Iam\Preferences\Domain\Entity\UserPreferences;
use Erpify\Iam\Preferences\Domain\Enum\Theme;
use Erpify\Iam\Preferences\Infrastructure\Http\UserPreferencesResourceMapper;
use Erpify\Shared\Uuid\Domain\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(UserPreferencesResourceMapper::class)]
final class UserPreferencesResourceMapperTest extends TestCase
{
    public function testNothingStoredIsANullThemeNotTheDefault(): void
    {
        $this->assertNull((new UserPreferencesResourceMapper())->toResource(null)->theme);
    }

    public function testAStoredSystemThemeIsSaidAsSuch(): void
    {
        $stored = UserPreferences::defaultsFor(Uuid::generate(), Uuid::generate());
        $stored->chooseTheme(Theme::SYSTEM);

        $this->assertSame('system', (new UserPreferencesResourceMapper())->toResource($stored)->theme);
    }
}

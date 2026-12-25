<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Preferences\Infrastructure;

use Erpify\Iam\Preferences\Domain\Entity\UserPreferences;
use Erpify\Iam\Preferences\Domain\Enum\Theme;
use Erpify\Iam\Preferences\Infrastructure\Http\UserPreferencesResourceMapper;
use Erpify\Shared\I18n\Domain\Locale;
use Erpify\Shared\Uuid\Domain\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(UserPreferencesResourceMapper::class)]
final class UserPreferencesResourceMapperTest extends TestCase
{
    public function testNothingStoredIsNullForEveryPreference(): void
    {
        $resource = (new UserPreferencesResourceMapper())->toResource(null);

        $this->assertNull($resource->theme);
        $this->assertNull($resource->language);
    }

    public function testAStoredSystemThemeIsSaidAsSuchBesideALanguageNeverChosen(): void
    {
        $stored = UserPreferences::undecided(Uuid::generate(), Uuid::generate());
        $stored->chooseTheme(Theme::SYSTEM);

        $resource = (new UserPreferencesResourceMapper())->toResource($stored);

        $this->assertSame('system', $resource->theme);
        $this->assertNull($resource->language);
    }

    public function testAStoredLanguageIsSaidBesideAThemeNeverChosen(): void
    {
        $stored = UserPreferences::undecided(Uuid::generate(), Uuid::generate());
        $stored->chooseLanguage(Locale::ES);

        $resource = (new UserPreferencesResourceMapper())->toResource($stored);

        $this->assertSame('es', $resource->language);
        $this->assertNull($resource->theme);
    }
}

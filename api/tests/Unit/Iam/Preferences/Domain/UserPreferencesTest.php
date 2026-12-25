<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Preferences\Domain;

use Erpify\Iam\Preferences\Domain\Entity\UserPreferences;
use Erpify\Iam\Preferences\Domain\Enum\Language;
use Erpify\Iam\Preferences\Domain\Enum\Theme;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Support\PHPUnit\FreezeSystemClockExtension;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(UserPreferences::class)]
final class UserPreferencesTest extends TestCase
{
    #[Override]
    protected function tearDown(): void
    {
        FreezeSystemClockExtension::pin();
    }

    public function testAPersonStartsHavingChosenNothing(): void
    {
        $userId = Uuid::generate();

        $preferences = UserPreferences::undecided(Uuid::generate(), $userId);

        $this->assertNull($preferences->theme());
        $this->assertNull($preferences->language());
        $this->assertTrue($preferences->isUndecided());
        $this->assertSame($userId, $preferences->userId());
    }

    public function testThePersonIsHeldInTheSpellingTheirRowIsSelectedBy(): void
    {
        $userId = Uuid::generate();

        $preferences = UserPreferences::undecided(Uuid::generate(), \strtoupper($userId));

        $this->assertSame($userId, $preferences->userId());
    }

    public function testItRefusesAPersonIdThatIsNotAUuid(): void
    {
        $this->expectException(InvalidUuidException::class);

        UserPreferences::undecided(Uuid::generate(), 'not-a-uuid');
    }

    public function testItRefusesAnIdThatIsNotAUuid(): void
    {
        $this->expectException(InvalidUuidException::class);

        UserPreferences::undecided('not-a-uuid', Uuid::generate());
    }

    public function testChoosingAThemeChangesItAndStampsTheChange(): void
    {
        $preferences = UserPreferences::undecided(Uuid::generate(), Uuid::generate());
        $later = SystemClock::now()->modify('+1 hour');
        SystemClock::set(new FixedClock($later));

        $preferences->chooseTheme(Theme::DARK);

        $this->assertSame(Theme::DARK, $preferences->theme());
        $this->assertNull($preferences->language(), 'choosing a theme says nothing about the language');
        $this->assertFalse($preferences->isUndecided());
        $this->assertSame($later, $preferences->getUpdatedAt());
    }

    public function testChoosingTheThemeAlreadyHeldLeavesTheRowUntouched(): void
    {
        $preferences = UserPreferences::undecided(Uuid::generate(), Uuid::generate());
        $preferences->chooseTheme(Theme::SYSTEM);

        $held = $preferences->getUpdatedAt();
        SystemClock::set(new FixedClock($held->modify('+1 hour')));

        $preferences->chooseTheme(Theme::SYSTEM);

        $this->assertSame($held, $preferences->getUpdatedAt());
    }

    public function testChoosingALanguageChangesItAndStampsTheChange(): void
    {
        $preferences = UserPreferences::undecided(Uuid::generate(), Uuid::generate());
        $later = SystemClock::now()->modify('+1 hour');
        SystemClock::set(new FixedClock($later));

        $preferences->chooseLanguage(Language::SPANISH);

        $this->assertSame(Language::SPANISH, $preferences->language());
        $this->assertNull($preferences->theme(), 'choosing a language says nothing about the theme');
        $this->assertFalse($preferences->isUndecided());
        $this->assertSame($later, $preferences->getUpdatedAt());
    }

    public function testChoosingTheLanguageAlreadyHeldLeavesTheRowUntouched(): void
    {
        $preferences = UserPreferences::undecided(Uuid::generate(), Uuid::generate());
        $preferences->chooseLanguage(Language::ENGLISH);

        $held = $preferences->getUpdatedAt();
        SystemClock::set(new FixedClock($held->modify('+1 hour')));

        $preferences->chooseLanguage(Language::ENGLISH);

        $this->assertSame($held, $preferences->getUpdatedAt());
    }
}

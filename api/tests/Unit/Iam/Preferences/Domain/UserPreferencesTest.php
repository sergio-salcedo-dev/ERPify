<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Preferences\Domain;

use Erpify\Iam\Preferences\Domain\Entity\UserPreferences;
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

    public function testAPersonStartsFromTheDefaults(): void
    {
        $userId = Uuid::generate();

        $preferences = UserPreferences::defaultsFor(Uuid::generate(), $userId);

        $this->assertSame(Theme::default(), $preferences->theme());
        $this->assertSame($userId, $preferences->userId());
    }

    public function testThePersonIsHeldInTheSpellingTheirRowIsSelectedBy(): void
    {
        $userId = Uuid::generate();

        $preferences = UserPreferences::defaultsFor(Uuid::generate(), \strtoupper($userId));

        $this->assertSame($userId, $preferences->userId());
    }

    public function testItRefusesAPersonIdThatIsNotAUuid(): void
    {
        $this->expectException(InvalidUuidException::class);

        UserPreferences::defaultsFor(Uuid::generate(), 'not-a-uuid');
    }

    public function testItRefusesAnIdThatIsNotAUuid(): void
    {
        $this->expectException(InvalidUuidException::class);

        UserPreferences::defaultsFor('not-a-uuid', Uuid::generate());
    }

    public function testChoosingAThemeChangesItAndStampsTheChange(): void
    {
        $preferences = UserPreferences::defaultsFor(Uuid::generate(), Uuid::generate());
        $later = SystemClock::now()->modify('+1 hour');
        SystemClock::set(new FixedClock($later));

        $preferences->chooseTheme(Theme::DARK);

        $this->assertSame(Theme::DARK, $preferences->theme());
        $this->assertEquals($later, $preferences->getUpdatedAt());
    }

    public function testChoosingTheThemeAlreadyHeldLeavesTheRowUntouched(): void
    {
        $preferences = UserPreferences::defaultsFor(Uuid::generate(), Uuid::generate());
        $created = $preferences->getUpdatedAt();
        SystemClock::set(new FixedClock($created->modify('+1 hour')));

        $preferences->chooseTheme(Theme::default());

        $this->assertEquals($created, $preferences->getUpdatedAt());
    }
}

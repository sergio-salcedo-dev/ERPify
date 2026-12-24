<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Preferences\Application;

use Erpify\Iam\Preferences\Application\ReadUserPreferences;
use Erpify\Iam\Preferences\Domain\Entity\UserPreferences;
use Erpify\Iam\Preferences\Domain\Enum\Theme;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Erpify\Shared\Uuid\Domain\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ReadUserPreferences::class)]
final class ReadUserPreferencesTest extends TestCase
{
    public function testAPersonWithoutARowGetsTheDefaultsAndNothingIsStored(): void
    {
        $repository = new InMemoryUserPreferencesRepository();
        $userId = Uuid::generate();

        $preferences = (new ReadUserPreferences($repository))->forUser($userId);

        $this->assertSame(Theme::default(), $preferences->theme());
        $this->assertSame($userId, $preferences->userId());
        $this->assertSame(0, $repository->saves);
        $this->assertNull($repository->findByUserId($userId));
    }

    public function testAPersonWithARowGetsWhatTheyChose(): void
    {
        $repository = new InMemoryUserPreferencesRepository();
        $userId = Uuid::generate();
        $stored = UserPreferences::defaultsFor(Uuid::generate(), $userId);
        $stored->chooseTheme(Theme::DARK);
        $repository->save($stored);

        $this->assertSame($stored, (new ReadUserPreferences($repository))->forUser($userId));
    }

    public function testItRefusesAnIdThatIsNotAUuidBeforeTheStoreIsTouched(): void
    {
        $this->expectException(InvalidUuidException::class);

        (new ReadUserPreferences(new InMemoryUserPreferencesRepository()))->forUser('not-a-uuid');
    }
}

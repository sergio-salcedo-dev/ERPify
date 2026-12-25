<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Preferences\Application;

use Erpify\Iam\Preferences\Application\UpdateUserPreferences;
use Erpify\Iam\Preferences\Domain\Enum\Language;
use Erpify\Iam\Preferences\Domain\Enum\Theme;
use Erpify\Shared\Uuid\Domain\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(UpdateUserPreferences::class)]
final class UpdateUserPreferencesTest extends TestCase
{
    public function testTheFirstWriteCreatesThePersonsRow(): void
    {
        $repository = new InMemoryUserPreferencesRepository();
        $userId = Uuid::generate();

        $updated = $this->useCase($repository)->update($userId, Theme::DARK);

        $this->assertSame(Theme::DARK, $updated->theme());
        $this->assertSame(Theme::DARK, $repository->findByUserId($userId)?->theme());
    }

    public function testALaterWriteReplacesTheChoiceInTheSameRow(): void
    {
        $repository = new InMemoryUserPreferencesRepository();
        $userId = Uuid::generate();
        $useCase = $this->useCase($repository);

        $first = $useCase->update($userId, Theme::DARK);
        $second = $useCase->update($userId, Theme::LIGHT);

        $this->assertSame($first, $second);
        $this->assertSame(Theme::LIGHT, $repository->findByUserId($userId)?->theme());
    }

    public function testAWriteOfOnePreferenceKeepsTheOther(): void
    {
        $repository = new InMemoryUserPreferencesRepository();
        $userId = Uuid::generate();
        $useCase = $this->useCase($repository);

        $useCase->update($userId, theme: Theme::DARK);
        $useCase->update($userId, language: Language::SPANISH);
        $stored = $useCase->update($userId, theme: Theme::LIGHT);

        $this->assertSame(Theme::LIGHT, $stored->theme());
        $this->assertSame(Language::SPANISH, $stored->language());
    }

    public function testALanguageAloneLeavesTheThemeUnchosen(): void
    {
        $repository = new InMemoryUserPreferencesRepository();

        $stored = $this->useCase($repository)->update(Uuid::generate(), language: Language::ENGLISH);

        $this->assertSame(Language::ENGLISH, $stored->language());
        $this->assertNull($stored->theme());
    }

    public function testOnePersonsWriteLeavesAnothersChoiceAlone(): void
    {
        $repository = new InMemoryUserPreferencesRepository();
        $one = Uuid::generate();
        $other = Uuid::generate();
        $useCase = $this->useCase($repository);

        $useCase->update($one, Theme::DARK);
        $useCase->update($other, Theme::LIGHT);

        $this->assertSame(Theme::DARK, $repository->findByUserId($one)?->theme());
    }

    private function useCase(InMemoryUserPreferencesRepository $repository): UpdateUserPreferences
    {
        return new UpdateUserPreferences($repository);
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Iam\Preferences\Application;

use Erpify\Iam\Preferences\Domain\Entity\UserPreferences;
use Erpify\Iam\Preferences\Domain\Enum\Theme;
use Erpify\Iam\Preferences\Domain\Repository\UserPreferencesRepository;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * Replaces a person's preferences with the ones submitted, creating their row on the first write.
 */
final readonly class UpdateUserPreferences
{
    public function __construct(
        private UserPreferencesRepository $preferences,
    ) {
    }

    public function update(string $userId, Theme $theme): UserPreferences
    {
        Uuid::ensure($userId);

        $preferences = $this->preferences->findByUserId($userId)
            ?? UserPreferences::defaultsFor(Uuid::generate(), $userId);
        $preferences->chooseTheme($theme);

        $this->preferences->save($preferences);

        return $preferences;
    }
}

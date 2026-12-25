<?php

declare(strict_types=1);

namespace Erpify\Iam\Preferences\Application;

use Erpify\Iam\Preferences\Domain\Entity\UserPreferences;
use Erpify\Iam\Preferences\Domain\Enum\Language;
use Erpify\Iam\Preferences\Domain\Enum\Theme;
use Erpify\Iam\Preferences\Domain\Repository\UserPreferencesRepository;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * Stores what a person chose, creating their row on the first write. A preference that is not named keeps the
 * value it has, and a call that names none stores nothing.
 *
 * No row is read before a write: the choices go to the store alone, which merges them into the row. A read here would
 * hand back the other preference as it was, and writing it again would undo a choice made meanwhile on another
 * device.
 */
final readonly class UpdateUserPreferences
{
    public function __construct(
        private UserPreferencesRepository $preferences,
    ) {
    }

    public function update(string $userId, ?Theme $theme, ?Language $language): UserPreferences
    {
        $chosen = UserPreferences::undecided(Uuid::generate(), $userId);

        if ($theme instanceof Theme) {
            $chosen->chooseTheme($theme);
        }

        if ($language instanceof Language) {
            $chosen->chooseLanguage($language);
        }

        if ($chosen->isUndecided()) {
            return $this->preferences->findByUserId($userId) ?? $chosen;
        }

        return $this->preferences->save($chosen);
    }
}

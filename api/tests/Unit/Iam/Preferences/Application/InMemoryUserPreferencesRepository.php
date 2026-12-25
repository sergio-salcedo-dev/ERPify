<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Preferences\Application;

use Erpify\Iam\Preferences\Domain\Entity\UserPreferences;
use Erpify\Iam\Preferences\Domain\Enum\Language;
use Erpify\Iam\Preferences\Domain\Enum\Theme;
use Erpify\Iam\Preferences\Domain\Repository\UserPreferencesRepository;
use Override;

final class InMemoryUserPreferencesRepository implements UserPreferencesRepository
{
    /** @var array<string, UserPreferences> */
    private array $byUserId = [];

    public int $saves = 0;

    #[Override]
    public function findByUserId(string $userId): ?UserPreferences
    {
        return $this->byUserId[\strtolower($userId)] ?? null;
    }

    #[Override]
    public function save(UserPreferences $chosen): UserPreferences
    {
        ++$this->saves;
        $stored = $this->byUserId[$chosen->userId()] ??= $chosen;

        $theme = $chosen->theme();
        $language = $chosen->language();

        if ($theme instanceof Theme) {
            $stored->chooseTheme($theme);
        }

        if ($language instanceof Language) {
            $stored->chooseLanguage($language);
        }

        return $stored;
    }

    #[Override]
    public function deleteForUser(string $userId): int
    {
        $key = \strtolower($userId);

        if (!\array_key_exists($key, $this->byUserId)) {
            return 0;
        }

        unset($this->byUserId[$key]);

        return 1;
    }
}

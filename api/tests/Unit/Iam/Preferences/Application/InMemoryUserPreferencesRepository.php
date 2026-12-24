<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Preferences\Application;

use Erpify\Iam\Preferences\Domain\Entity\UserPreferences;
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
    public function save(UserPreferences $preferences): void
    {
        ++$this->saves;
        $this->byUserId[$preferences->userId()] = $preferences;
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

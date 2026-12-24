<?php

declare(strict_types=1);

namespace Erpify\Iam\Preferences\Application;

use Erpify\Iam\Preferences\Domain\Entity\UserPreferences;
use Erpify\Iam\Preferences\Domain\Repository\UserPreferencesRepository;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * Answers a person's preferences, or nothing for someone who never chose anything. "Never chose" is told
 * apart from "chose the default" on purpose: a caller handed a default would apply it over whatever the
 * person's device already shows. Reading never writes.
 */
final readonly class ReadUserPreferences
{
    public function __construct(
        private UserPreferencesRepository $preferences,
    ) {
    }

    public function forUser(string $userId): ?UserPreferences
    {
        Uuid::ensure($userId);

        return $this->preferences->findByUserId($userId);
    }
}

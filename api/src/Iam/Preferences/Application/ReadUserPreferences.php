<?php

declare(strict_types=1);

namespace Erpify\Iam\Preferences\Application;

use Erpify\Iam\Preferences\Domain\Entity\UserPreferences;
use Erpify\Iam\Preferences\Domain\Repository\UserPreferencesRepository;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * Answers a person's preferences. Someone who never chose anything has no row, and gets the defaults as an
 * aggregate that is not stored: reading never writes.
 */
final readonly class ReadUserPreferences
{
    public function __construct(
        private UserPreferencesRepository $preferences,
    ) {
    }

    public function forUser(string $userId): UserPreferences
    {
        Uuid::ensure($userId);

        return $this->preferences->findByUserId($userId)
            ?? UserPreferences::defaultsFor(Uuid::generate(), $userId);
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Iam\Preferences\Domain\Repository;

use Erpify\Iam\Preferences\Domain\Entity\UserPreferences;

interface UserPreferencesRepository
{
    public function findByUserId(string $userId): ?UserPreferences;

    /**
     * Stores the person's preferences whether or not a row exists yet. Two writers creating the first row at
     * once both succeed and the later statement wins; neither is told about the other.
     *
     * The store decides the row's change stamp: it moves only when a stored value changes, and never
     * backwards. The instance handed in is not tracked afterwards, so nothing writes it a second time.
     */
    public function save(UserPreferences $preferences): void;

    /**
     * @return int how many rows were removed (0 or 1)
     */
    public function deleteForUser(string $userId): int;
}

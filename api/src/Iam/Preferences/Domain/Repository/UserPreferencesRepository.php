<?php

declare(strict_types=1);

namespace Erpify\Iam\Preferences\Domain\Repository;

use Erpify\Iam\Preferences\Domain\Entity\UserPreferences;

interface UserPreferencesRepository
{
    public function findByUserId(string $userId): ?UserPreferences;

    /**
     * Stores what the person chose, whether or not a row exists yet, and answers what the row now holds. A
     * preference `$chosen` leaves undecided keeps its stored value, so a writer that knows of one preference
     * cannot undo another one. Two writers creating the first row at once both succeed, and for a preference
     * both of them chose the later statement wins; neither is told about the other.
     *
     * The store decides the row's change stamp: it moves only when a stored value changes, and never
     * backwards. `$chosen` is not tracked afterwards, so nothing writes it a second time.
     */
    public function save(UserPreferences $chosen): UserPreferences;

    /**
     * @return int how many rows were removed (0 or 1)
     */
    public function deleteForUser(string $userId): int;
}

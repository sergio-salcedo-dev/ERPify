<?php

declare(strict_types=1);

namespace Erpify\Iam\Preferences\Application;

use Erpify\Iam\Preferences\Domain\Repository\UserPreferencesRepository;
use Erpify\Shared\Privacy\Application\ErasedPersonReferences;
use Erpify\Shared\Privacy\Application\PersonReferenceErasure;
use Erpify\Shared\Uuid\Domain\Uuid;
use Override;

/**
 * Removes the preferences row of an erased person. The row is deleted rather than scrubbed: it describes
 * nothing but that person's choices, so nothing of it has a meaning once they are gone.
 *
 * Reached through {@see PersonReferenceErasure}, inside the caller's transaction, and it locks no table but
 * its own.
 */
final readonly class PurgeUserPreferences implements PersonReferenceErasure
{
    public const string HOLDER = 'preferences';

    public function __construct(
        private UserPreferencesRepository $preferences,
    ) {
    }

    #[Override]
    public function eraseReferencesTo(string $subjectId): ErasedPersonReferences
    {
        Uuid::ensure($subjectId);

        return ErasedPersonReferences::heldBy(self::HOLDER, $this->preferences->deleteForUser($subjectId));
    }
}

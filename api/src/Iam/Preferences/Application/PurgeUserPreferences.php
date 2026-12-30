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
    public function eraseReferencesTo(string $subjectId, ?string $organizationId = null): ErasedPersonReferences
    {
        Uuid::ensure($subjectId);

        // The row is the person's and of no organization, so leaving one leaves it.
        return ErasedPersonReferences::heldBy(
            self::HOLDER,
            null === $organizationId ? $this->preferences->deleteForUser($subjectId) : 0,
        );
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

/**
 * Outcome of {@see EraseIdentitySubject}, so the CLI can report what a run actually removed and an
 * idempotent re-run (nothing live, nothing pending) can skip the self-audit.
 *
 * The two credential-recovery counts stay separate rather than summing into one "artefacts removed": they
 * are different tables with different lifetimes — a reset token dies within the hour, a recovery secret has
 * a ten-year TTL and no sweep — and an operator reading a single figure could not tell which of them a
 * surprising number came from.
 *
 * `erasedTotpScope` is the encryption scope of the second factor this run deleted, whose key it tombstoned or found
 * tombstoned, or `null`. It is carried so the compliance entry can name it: a destroyed key with no
 * `GDPR_SUBJECT_ERASED` entry carrying its scope is a divergence the subject-erasure reconciler reports for ever.
 * `avatarReleaseQueued` is 1 when the identity held an avatar whose destruction this run QUEUED: the bytes are gone
 * only once the queue drains, so the name says what was done, not what will have happened.
 * `owedAdministratorAlertsDeleted` counts the alerts the other administrators were still owed about the subject; a
 * row can outlive its identity until a delivery finds the identity gone, so it answers on its own too.
 * The four trailing members default so a result that erased no second factor, held no avatar and was owed no alert
 * reads as one.
 */
final readonly class IdentityErasureResult
{
    public function __construct(
        public string $userId,
        public bool $identityErased,
        public int $resetTokensDeleted,
        public int $recoverySecretsDeleted,
        public int $totpFactorsDeleted = 0,
        public ?string $erasedTotpScope = null,
        public int $avatarReleaseQueued = 0,
        public ErasedRows $owedAdministratorAlertsDeleted = new ErasedRows(0, 0),
    ) {
    }

    public function erasedAnything(): bool
    {
        return $this->identityErased
            || $this->resetTokensDeleted > 0
            || $this->recoverySecretsDeleted > 0
            || $this->totpFactorsDeleted > 0
            || $this->owedAdministratorAlertsDeleted->total > 0;
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain\Entity;

use DateInterval;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Erpify\Iam\Identity\Domain\Exception\SecondFactorAlreadyEnabled;
use Erpify\Iam\Identity\Domain\Exception\SecondFactorNotEnrolled;
use Erpify\Shared\Kernel\Domain\Aggregate\AggregateRoot;
use Erpify\Shared\Privacy\Domain\PersonSubjectReference;
use Erpify\Shared\Uuid\Domain\Uuid;
use LogicException;

/**
 * An identity's time-based second factor: the sealed shared secret, whether its owner has confirmed it, and the
 * last time step a code was accepted at. State-oriented by the owner's decision — the current snapshot is the
 * whole business, and the audit trail records each transition.
 *
 * **Pending until confirmed, and only for a while.** An enrolment writes the row with no `enabledAt`; only a valid
 * code computed from the secret enables it, so a factor its owner never managed to set up gates nothing. A pending
 * enrolment closes {@see PENDING_TTL} after it started, or once it has refused {@see MAX_FAILED_CONFIRMATIONS}
 * wrong codes, whichever comes first, and a closed one can never be confirmed. That cap is the wall on guessing the
 * confirmation code: the count lives on this row, so it survives a deploy and is serialised by the row lock, which
 * the rate limiter in front of the route is not (it attenuates, owner's decision of 2026-11-28, ADR D3). Only a new
 * enrolment, behind a password re-proof, restarts a pending factor: a new secret under the same scope, a new start
 * and a zeroed count. An enabled factor may not be restarted, because replacing it would remove the owner's
 * authenticator without the code the owner holds.
 *
 * **The secret is held only as ciphertext**, sealed by the Application layer under {@see $scopeId} with an
 * associated data bound to {@see $userId}: this aggregate never sees the plaintext, so nothing that serialises
 * or logs it can leak one. The scope id is random and minted with the row rather than derived from the person's
 * id, because the key's tombstone and the erasure evidence that answers it outlive the person; a scope named by
 * the person would keep their id in both for ever. It is held lower-cased and unique, because keystore scopes
 * compare exactly: the spelling that seals is the spelling that destroys. The associated data is what binds the
 * ciphertext to the identity: a sealed value copied onto another identity's row does not authenticate there.
 *
 * **A code is accepted once.** {@see $lastAcceptedStep} is the step the last accepted code matched, and the
 * algorithm port refuses any code at or before it, so a code read over a shoulder cannot be replayed inside its
 * own window.
 *
 * **An enabled factor bounds guessing its code on this row.** {@see $failedCodeAttempts} counts consecutive refused
 * codes; the {@see MAX_FAILED_CODES}th locks the second step ({@see $secondStepLockedAt}), and a locked factor accepts
 * no code at all, the right one included. Only an accepted code zeroes the count: a correct password, a password
 * reset, a recovery-secret redemption, an administrator's unlock, a deploy and the passage of time leave it as it
 * is, because each of them is something whoever is guessing can also do (owner's decisions of 2026-11-28 and
 * 2026-11-29). The count is the wall, serialised by the row lock and committed with every refusal; the rate limiter
 * in front of the routes only attenuates. Two notices are owed from this row and sent from a maintenance tick, never
 * from the request that tripped them: the lock, once per lock ({@see $secondStepLockNotifiedAt}, and
 * {@see $liftedLockUntoldAt} for a lock a recovery code lifted before it was told, so the lift does not discharge it),
 * and an accepted code that cleared {@see CLEARED_FAILURES_NOTICE_THRESHOLD} or more refusals
 * ({@see $clearedFailuresPendingNotice}), which is the trace an attacker staying under the lock leaves.
 *
 * **An enabled factor carries single-use recovery codes, as digests only** ({@see $recoveryCodeDigests}): an
 * issue replaces every earlier code, a code is spent by removing its digest under the row lock, so two requests
 * presenting the same code cannot both spend it, and spending one is the only thing besides an administrator's
 * reset that lifts the lock. Each use is owed its owner a notice ({@see $recoveryCodesUsedPendingNotice}), sent
 * from the same tick.
 *
 * One row per identity ({@see $userId} is unique). No foreign key to `identity_user`, like every person reference
 * in this schema: the identity erasure deletes this row and destroys its key in the same transaction.
 *
 * Its public surface counts the transitions of two lifecycles, the pending enrolment's and the enabled factor's
 * second step with its notices and recovery codes, plus the read accessors their callers decide on, which is why it
 * stands above the default threshold rather than being split into an anaemic holder and a policy around it.
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods")
 * @SuppressWarnings("PHPMD.ExcessiveClassLength") the same two lifecycles
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity") the same two lifecycles
 * @SuppressWarnings("PHPMD.TooManyMethods") the same two lifecycles, with the recovery codes the enabled one carries
 */
#[ORM\Entity]
#[ORM\Table(name: 'identity_totp_factor')]
#[ORM\UniqueConstraint(name: 'uniq_identity_totp_factor_user_id', columns: ['user_id'])]
#[ORM\UniqueConstraint(name: 'uniq_identity_totp_factor_scope_id', columns: ['scope_id'])]
final class TotpFactor extends AggregateRoot
{
    /** How long a pending enrolment stays confirmable after it was started or last restarted. */
    public const string PENDING_TTL = 'PT10M';

    /** How many wrong codes a pending enrolment refuses before it closes. */
    public const int MAX_FAILED_CONFIRMATIONS = 5;

    /** How many consecutive refused codes lock an enabled factor's second step. */
    public const int MAX_FAILED_CODES = 10;

    /** How many consecutive refusals an accepted code must clear before its owner is told about them. */
    public const int CLEARED_FAILURES_NOTICE_THRESHOLD = 3;

    #[ORM\Column(name: 'user_id', type: Types::GUID)]
    #[PersonSubjectReference(erasedBy: 'src/Iam/Identity/Application/EraseIdentitySubject.php')]
    private string $userId;

    #[ORM\Column(name: 'scope_id', type: Types::GUID)]
    private string $scopeId;

    #[ORM\Column(name: 'enabled_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $enabledAt = null;

    #[ORM\Column(name: 'last_accepted_step', type: Types::INTEGER, nullable: true)]
    private ?int $lastAcceptedStep = null;

    #[ORM\Column(name: 'failed_confirm_attempts', type: Types::INTEGER)]
    private int $failedConfirmAttempts = 0;

    #[ORM\Column(name: 'failed_code_attempts', type: Types::INTEGER, options: ['default' => 0])]
    private int $failedCodeAttempts = 0;

    #[ORM\Column(name: 'second_step_locked_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $secondStepLockedAt = null;

    #[ORM\Column(name: 'second_step_lock_notified_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $secondStepLockNotifiedAt = null;

    /**
     * How many locks have tripped: the ordinal of the latest is what a notice discharges, since a stored instant cannot
     * tell two locks inside one second apart.
     */
    #[ORM\Column(name: 'second_step_lock_seq', type: Types::INTEGER, options: ['default' => 0])]
    private int $secondStepLockSeq = 0;

    /** The instant of a lock a recovery code lifted before its notice went out, until a notice tells it. */
    #[ORM\Column(name: 'lifted_lock_untold_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $liftedLockUntoldAt = null;

    #[ORM\Column(name: 'cleared_failures_pending_notice', type: Types::INTEGER, options: ['default' => 0])]
    private int $clearedFailuresPendingNotice = 0;

    /** @var list<string> the digests of the recovery codes not yet spent; never a code in clear */
    #[ORM\Column(name: 'recovery_code_digests', type: Types::JSON, options: ['default' => '[]'])]
    private array $recoveryCodeDigests = [];

    #[ORM\Column(name: 'recovery_codes_used_pending_notice', type: Types::INTEGER, options: ['default' => 0])]
    private int $recoveryCodesUsedPendingNotice = 0;

    /** How mailing the owner's notices is going, so ones that keep failing are tried less and less often. */
    #[ORM\Embedded(class: NoticeRetry::class, columnPrefix: 'notice_')]
    private NoticeRetry $noticeRetry;

    private function __construct(
        string $id,
        string $userId,
        string $scopeId,
        #[ORM\Column(name: 'sealed_secret', type: Types::TEXT)]
        private string $sealedSecret,
        #[ORM\Column(name: 'enrolment_started_at', type: Types::DATETIME_IMMUTABLE)]
        private DateTimeImmutable $enrolmentStartedAt,
    ) {
        parent::__construct();

        Uuid::ensure($id);
        Uuid::ensure($userId);
        Uuid::ensure($scopeId);

        $this->id = $id;
        $this->userId = \strtolower($userId);
        $this->scopeId = \strtolower($scopeId);
        $this->noticeRetry = new NoticeRetry();
    }

    /**
     * A pending enrolment started at `$at`. `$sealedSecret` is the ciphertext the caller produced under `$scopeId`
     * for `$userId`.
     */
    public static function enrol(
        string $id,
        string $userId,
        string $scopeId,
        string $sealedSecret,
        DateTimeImmutable $at,
    ): self {
        return new self($id, $userId, $scopeId, $sealedSecret, $at);
    }

    /**
     * Restarts a pending enrolment at `$at` with a new secret sealed under the same scope, which also restarts the
     * time it stays confirmable.
     *
     * @throws SecondFactorAlreadyEnabled when the factor is already enabled
     */
    public function restartEnrolment(string $sealedSecret, DateTimeImmutable $at): void
    {
        $this->ensureNotEnabled();

        $this->sealedSecret = $sealedSecret;
        $this->enrolmentStartedAt = $at;
        $this->failedConfirmAttempts = 0;
        $this->updatedAt = $at;
    }

    /**
     * Whether this factor is a pending enrolment that can no longer be confirmed at `$now`: started or last
     * restarted {@see PENDING_TTL} ago or more, or out of wrong codes. An enabled factor never closes.
     */
    public function pendingEnrolmentClosedAt(DateTimeImmutable $now): bool
    {
        if ($this->isEnabled()) {
            return false;
        }

        return $this->failedConfirmAttempts >= self::MAX_FAILED_CONFIRMATIONS
            || $this->enrolmentStartedAt->add(new DateInterval(self::PENDING_TTL)) <= $now;
    }

    /**
     * Counts one wrong code against this pending enrolment. The caller persists the count even though it refuses
     * the request, or the cap would reset with every refusal.
     *
     * @throws SecondFactorAlreadyEnabled when the factor is already enabled
     */
    public function recordFailedConfirmation(DateTimeImmutable $at): void
    {
        $this->ensureNotEnabled();

        ++$this->failedConfirmAttempts;
        $this->updatedAt = $at;
    }

    /**
     * Enables the factor once its owner has presented a code matching `$acceptedStep`, which becomes the step no
     * later code may repeat.
     *
     * @throws SecondFactorAlreadyEnabled when the factor is already enabled
     */
    public function enable(int $acceptedStep, DateTimeImmutable $at): void
    {
        $this->ensureNotEnabled();

        $this->enabledAt = $at;
        $this->lastAcceptedStep = $acceptedStep;
        $this->updatedAt = $at;
    }

    /**
     * Records the code its owner presented at the second step as accepted at `$acceptedStep`, which becomes the step
     * no later code may repeat, and zeroes the consecutive refusals ({@see clearRefusals()}).
     *
     * @throws SecondFactorNotEnrolled when the factor is not enabled
     * @throws LogicException          when the second step is locked: only a recovery code lifts it, so the caller
     *                                 must refuse
     */
    public function acceptCode(int $acceptedStep, DateTimeImmutable $at): void
    {
        $this->ensureEnabled();

        if ($this->isSecondStepLocked()) {
            throw new LogicException('A locked second step accepts no code.');
        }

        $this->lastAcceptedStep = $acceptedStep;
        $this->clearRefusals($at);
    }

    /**
     * Replaces every recovery code with the `$digests` of a fresh issue, so the codes of an earlier issue stop being
     * accepted in the transaction that saves this.
     *
     * @param list<string> $digests
     *
     * @throws SecondFactorNotEnrolled when the factor is not enabled
     */
    public function replaceRecoveryCodes(array $digests, DateTimeImmutable $at): void
    {
        $this->ensureEnabled();

        $this->recoveryCodeDigests = $digests;
        $this->updatedAt = $at;
    }

    /**
     * Spends the recovery code whose digest is `$digest` when this factor still holds it, and reports whether it did.
     * Every held digest is compared, matched or not, so the time taken does not say which one came close.
     *
     * A recovery code is the one code a LOCKED second step still takes, because it is how its owner gets back in
     * without an administrator (owner's decision of 2026-11-28): spending one lifts the lock and zeroes the refusals as
     * an accepted code does, the refusals it clears are owed their notice as {@see acceptCode()}'s are, and the use
     * itself is owed a notice of its own. A lock lifted untold stays owed: whoever lifted it may not be the owner.
     *
     * @throws SecondFactorNotEnrolled when the factor is not enabled
     */
    public function acceptRecoveryCode(string $digest, DateTimeImmutable $at): bool
    {
        $this->ensureEnabled();

        $remaining = \array_values(\array_filter(
            $this->recoveryCodeDigests,
            static fn (string $held): bool => !\hash_equals($held, $digest),
        ));

        if (\count($remaining) === \count($this->recoveryCodeDigests)) {
            return false;
        }

        $this->recoveryCodeDigests = $remaining;
        ++$this->recoveryCodesUsedPendingNotice;
        $this->liftedLockUntoldAt = $this->awaitsInForceLockNotice()
            ? $this->secondStepLockedAt
            : $this->liftedLockUntoldAt;
        $this->secondStepLockedAt = null;
        $this->secondStepLockNotifiedAt = null;
        $this->clearRefusals($at);

        return true;
    }

    public function recoveryCodesRemaining(): int
    {
        return \count($this->recoveryCodeDigests);
    }

    /**
     * How many recovery codes were spent since the last notice told their owner.
     */
    public function recoveryCodesUsedPendingNotice(): int
    {
        return $this->recoveryCodesUsedPendingNotice;
    }

    /**
     * Discharges the `$told` uses a notice reported; any spent since it was decided stay owed.
     */
    public function markRecoveryCodeNoticeSent(int $told, DateTimeImmutable $at): void
    {
        $this->recoveryCodesUsedPendingNotice = \max(0, $this->recoveryCodesUsedPendingNotice - $told);
        $this->updatedAt = $at;
    }

    /**
     * Counts one refused code against the enabled factor, locked or not, and reports whether this refusal is the one
     * that locked it. The caller persists the count even though it refuses the request, or the lock would never be
     * reached.
     *
     * @throws SecondFactorNotEnrolled when the factor is not enabled
     */
    public function recordRefusedCode(DateTimeImmutable $at): bool
    {
        $this->ensureEnabled();

        ++$this->failedCodeAttempts;
        $this->updatedAt = $at;

        if ($this->isSecondStepLocked() || $this->failedCodeAttempts < self::MAX_FAILED_CODES) {
            return false;
        }

        $this->secondStepLockedAt = $at;
        $this->secondStepLockNotifiedAt = null;
        ++$this->secondStepLockSeq;

        return true;
    }

    public function isSecondStepLocked(): bool
    {
        return $this->secondStepLockedAt instanceof DateTimeImmutable;
    }

    /** Whether a lock has not been told to its owner yet: the one in force, or one a recovery code lifted first. */
    public function awaitsLockNotice(): bool
    {
        return $this->awaitsInForceLockNotice() || $this->liftedLockUntoldAt instanceof DateTimeImmutable;
    }

    /** The ordinal of the lock a notice owes, or `null`: the latest, in force or lifted. */
    public function untoldLock(): ?int
    {
        return $this->awaitsLockNotice() ? $this->secondStepLockSeq : null;
    }

    /**
     * Discharges the lock whose ordinal is `$noticedLock` and any before it. When another has tripped since, a recovery
     * code lifted the noticed one first: what it left owed goes and the later lock keeps owing its own notice.
     */
    public function markLockNoticeSent(int $noticedLock, DateTimeImmutable $at): void
    {
        $isLatest = $this->secondStepLockSeq === $noticedLock;
        $isLocked = $this->isSecondStepLocked();

        if (!$isLatest && !$isLocked) {
            return;
        }

        $this->liftedLockUntoldAt = null;
        $this->secondStepLockNotifiedAt = $isLatest && $isLocked ? $at : $this->secondStepLockNotifiedAt;
        $this->updatedAt = $at;
    }

    /**
     * How many cleared refusals are still owed a notice: the sum over every accepted code since the last notice that
     * cleared {@see CLEARED_FAILURES_NOTICE_THRESHOLD} or more; zero otherwise.
     */
    public function clearedFailuresPendingNotice(): int
    {
        return $this->clearedFailuresPendingNotice;
    }

    /**
     * Discharges the `$told` cleared refusals a notice reported; any cleared since it was decided stay owed.
     */
    public function markClearedFailuresNoticeSent(int $told, DateTimeImmutable $at): void
    {
        $this->clearedFailuresPendingNotice = \max(0, $this->clearedFailuresPendingNotice - $told);
        $this->updatedAt = $at;
    }

    /** Whether the notices owed are put off past `$now`, because mailing them failed. */
    public function holdsNoticesAt(DateTimeImmutable $now): bool
    {
        return $this->noticeRetry->holdsAt($now);
    }

    /** Counts a try at `$at` that left something untold and puts the next one off; what is owed stays owed. */
    public function recordUndeliveredNotice(DateTimeImmutable $at): void
    {
        $this->noticeRetry->recordFailure($at);
        $this->updatedAt = $at;
    }

    public function recordNoticesDelivered(): void
    {
        $this->noticeRetry->clear();
    }

    public function secondStepLockedAt(): ?DateTimeImmutable
    {
        return $this->secondStepLockedAt;
    }

    public function failedCodeAttempts(): int
    {
        return $this->failedCodeAttempts;
    }

    public function isEnabled(): bool
    {
        return $this->enabledAt instanceof DateTimeImmutable;
    }

    public function userId(): string
    {
        return $this->userId;
    }

    public function scopeId(): string
    {
        return $this->scopeId;
    }

    public function sealedSecret(): string
    {
        return $this->sealedSecret;
    }

    public function enabledAt(): ?DateTimeImmutable
    {
        return $this->enabledAt;
    }

    public function lastAcceptedStep(): ?int
    {
        return $this->lastAcceptedStep;
    }

    /**
     * Zeroes the consecutive refusals an accepted code ends. When they reached
     * {@see CLEARED_FAILURES_NOTICE_THRESHOLD}, their number is ADDED to what the owner's notice still owes, so a
     * second clearing before the notice leaves is told too rather than replacing the first.
     */
    private function clearRefusals(DateTimeImmutable $at): void
    {
        if ($this->failedCodeAttempts >= self::CLEARED_FAILURES_NOTICE_THRESHOLD) {
            $this->clearedFailuresPendingNotice += $this->failedCodeAttempts;
        }

        $this->failedCodeAttempts = 0;
        $this->updatedAt = $at;
    }

    private function awaitsInForceLockNotice(): bool
    {
        return $this->isSecondStepLocked() && !$this->secondStepLockNotifiedAt instanceof DateTimeImmutable;
    }

    private function ensureEnabled(): void
    {
        if (!$this->isEnabled()) {
            throw new SecondFactorNotEnrolled();
        }
    }

    private function ensureNotEnabled(): void
    {
        if ($this->isEnabled()) {
            throw new SecondFactorAlreadyEnabled();
        }
    }
}

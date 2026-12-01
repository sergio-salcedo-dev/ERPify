<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Closure;
use DateTimeImmutable;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Repository\AdministratorAddressBook;
use Erpify\Iam\Identity\Domain\Repository\SecondStepNoticeDirectory;
use Erpify\Iam\Identity\Domain\Repository\TotpFactorRepository;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Persistence\Application\TransactionManager;
use LogicException;

/**
 * Sends the notices an enabled second factor's row owes, from the identity maintenance tick and never from the
 * request that caused them (owner's decisions of 2026-11-29): the owner is told once per lock that the second step
 * locked, and, when the locked identity holds `ADMIN`, every other active administrator is alerted too — both also
 * when a recovery code lifted the lock before the tick, which leaves them owed rather than discharging them, the
 * owner's then in one past-tense mail that stands for the refusals the code cleared (director's decision of
 * 2026-12-01, under the owner's delegation);
 * and the owner is told when an accepted code cleared {@see TotpFactor::CLEARED_FAILURES_NOTICE_THRESHOLD} or more
 * consecutive refusals — a trace of guessing at that volume, blind to fewer guesses between the owner's successes
 * (`PRODUCTION_SECURITY_CHECKLIST.md` §7); and the owner is told when a recovery code was used, outside the timing of
 * the request that spent it (owner's decision of 2026-11-28). Nothing exercisable is in any of them.
 *
 * **Read under the locks, sent outside them, stamped under them again.** What is owed is read with the identity's
 * row and then the factor's held, in the erasure's lock order, and the transaction ends before any mail leaves, so
 * no row is held across an SMTP exchange. A notice is stamped only behind a send that succeeded, re-reading the rows
 * first, and discharges only what the notice reported — the lock that was in force when it was read, the numbers of
 * cleared refusals and of recovery-code uses it counted: a mailer outage never buys silence about a live lock, and a
 * delivery whose stamp then fails is sent again on the next tick, the at-least-once side
 * {@see NotifyLockedIdentities} takes too. A factor deleted in between — a disable, a reset, an erasure — stamps
 * nothing.
 *
 * A persistence fault ends the tick rather than being absorbed per row, for the reason {@see NotifyLockedIdentities}
 * records; the next tick finds the same candidates.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the two directories, the two repositories, the mail and the unit
 *                                                   of work are the participants of one sweep
 */
final readonly class NotifySecondStepNotices
{
    public function __construct(
        private SecondStepNoticeDirectory $directory,
        private UserRepository $users,
        private TotpFactorRepository $factors,
        private AdministratorAddressBook $administrators,
        private SendSecondStepNoticeEmailBestEffort $sender,
        private TransactionManager $transactionManager,
        private Clock $clock,
    ) {
    }

    public function notifyOwners(): void
    {
        $now = $this->clock->now();

        foreach ($this->directory->owedNotices() as $userId) {
            $this->notify($userId, $now);
        }
    }

    private function notify(string $userId, DateTimeImmutable $now): void
    {
        $owed = $this->owedTo($userId);

        if (!$owed instanceof OwedSecondStepNotice) {
            return;
        }

        $email = $owed->owner->email();
        $mail = $this->sender;
        $uses = $owed->recoveryCodesUsed;
        $ownerTold = $owed->owesLockNotice() && $this->tellOwnerOfTheLock($owed);
        $alerted = $owed->owesLockNotice() && $this->alertAdministrators($owed->owner, $userId);
        // The lifted lock's mail already told its owner the wrong codes the lifting code cleared.
        $clearedTold = $ownerTold ? $owed->clearedFailures : 0;

        if (!$owed->owedLockWasLifted()) {
            $clearedTold = $this->toldCount(
                $owed->clearedFailures,
                static fn (): bool => $mail->sendClearedFailuresNotice($email),
            );
        }

        $told = new OwedSecondStepNotice(
            $owed->owner,
            $owed->factorId,
            $ownerTold || $alerted ? $owed->noticedLock : null,
            $clearedTold,
            $this->toldCount($uses, static fn (): bool => $mail->sendRecoveryCodeUsedNotice($email, $uses)),
        );

        if ($told->owesAnyNotice()) {
            $this->stamp($userId, $now, $told);
        }
    }

    /**
     * `$owed` when something is owed and its notice left, zero otherwise: the number the stamp may discharge.
     *
     * @param Closure(): bool $send
     */
    private function toldCount(int $owed, Closure $send): int
    {
        return 0 < $owed && $send() ? $owed : 0;
    }

    /**
     * The identity and which notices it is owed, read under its rows' locks; `null` when it owes none,
     * or is gone.
     */
    private function owedTo(string $userId): ?OwedSecondStepNotice
    {
        return $this->transactionManager->transactional(function () use ($userId): ?OwedSecondStepNotice {
            $user = $this->users->findByIdForUpdate($userId);
            $factor = $user instanceof User ? $this->factors->findByUserIdForUpdate($userId) : null;

            if (!$user instanceof User || !$factor instanceof TotpFactor) {
                return null;
            }

            $owed = new OwedSecondStepNotice(
                $user,
                $factor->getId() ?? throw new LogicException('A persisted factor must have an id.'),
                $factor->untoldLock(),
                $factor->clearedFailuresPendingNotice(),
                $factor->recoveryCodesUsedPendingNotice(),
                $factor->secondStepLockedAt(),
            );

            return $owed->owesAnyNotice() ? $owed : null;
        });
    }

    /**
     * Discharges what was told and nothing more: the lock stamp lands only on the lock that was noticed, and the
     * cleared refusals and recovery-code uses are reduced by the numbers reported, so any counted since stay owed;
     * and only on the factor the notice was read from, never on one enrolled in its place since.
     */
    private function stamp(string $userId, DateTimeImmutable $now, OwedSecondStepNotice $told): void
    {
        $this->transactionManager->transactional(function () use ($userId, $now, $told): void {
            $factor = $this->users->findByIdForUpdate($userId) instanceof User
                ? $this->factors->findByUserIdForUpdate($userId)
                : null;

            if (!$factor instanceof TotpFactor || $factor->getId() !== $told->factorId) {
                return;
            }

            if ($told->noticedLock instanceof DateTimeImmutable) {
                $factor->markLockNoticeSent($told->noticedLock, $now);
            }

            if ($told->owesClearedFailuresNotice()) {
                $factor->markClearedFailuresNoticeSent($told->clearedFailures, $now);
            }

            if ($told->owesRecoveryCodeNotice()) {
                $factor->markRecoveryCodeNoticeSent($told->recoveryCodesUsed, $now);
            }

            $this->factors->save($factor);
        });
    }

    /**
     * The owner's notice of the lock. A lock a recovery code lifted before this tick is told in the past tense, and
     * that one mail also tells the wrong codes the lifting code cleared — they are the lock's own refusals — so the
     * owner gets one mail for the event rather than a lock notice and a cleared-refusals notice about the same codes.
     */
    private function tellOwnerOfTheLock(OwedSecondStepNotice $owed): bool
    {
        return $owed->owedLockWasLifted()
            ? $this->sender->sendLiftedLockNotice($owed->owner->email())
            : $this->sender->sendLockNotice($owed->owner->email());
    }

    /**
     * Every other active administrator when the identity holds `ADMIN`, whether its lock is still in force or not. The
     * lock counts as told when the owner or any of them was reached, so an owner's dead mailbox cannot keep the
     * administrators from hearing.
     */
    private function alertAdministrators(User $user, string $userId): bool
    {
        if (!\in_array(Role::ADMIN, $user->roles(), true)) {
            return false;
        }

        $reached = false;

        foreach ($this->administrators->activeAdministratorsOtherThan($userId) as $administrator) {
            $reached = $this->sender->sendAdministratorAlert($administrator) || $reached;
        }

        return $reached;
    }
}

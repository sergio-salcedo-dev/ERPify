<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Closure;
use DateTimeImmutable;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\MailRecipient;
use Erpify\Iam\Identity\Domain\Repository\SecondStepNoticeDirectory;
use Erpify\Iam\Identity\Domain\Repository\TotpFactorRepository;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Persistence\Application\TransactionManager;
use LogicException;
use Random\Randomizer;
use SensitiveParameter;

/**
 * Sends the notices an enabled second factor's row owes its owner, from the identity maintenance tick and never from
 * the request that caused them (owner's decisions of 2026-11-29): the owner is told once per lock that the second
 * step locked — also when a recovery code lifted the lock before the tick, which leaves it owed rather than
 * discharging it, then in one past-tense mail that stands for the refusals the code cleared (director's decision of
 * 2026-12-01, under the owner's delegation);
 * and the owner is told when an accepted code cleared {@see TotpFactor::CLEARED_FAILURES_NOTICE_THRESHOLD} or more
 * consecutive refusals — a trace of guessing at that volume, blind to fewer guesses between the owner's successes
 * (`PRODUCTION_SECURITY_CHECKLIST.md` §7); and the owner is told when a recovery code was used, outside the timing of
 * the request that spent it (owner's decision of 2026-11-28). Nothing exercisable is in any of them.
 *
 * **The owner is this sweep's one audience.** The other administrators' alert about a lock is an
 * {@see \Erpify\Iam\Identity\Domain\Entity\OwedAdministratorAlert} the locking refusal wrote, delivered by
 * {@see DeliverOwedAdministratorAlerts}; the lock stamped here is the owner's notice alone, so reaching one audience
 * never discharges the other.
 *
 * **Read under the locks, sent outside them, stamped under them again.** What is owed is read with the identity's
 * row and then the factor's held, in the erasure's lock order, and the transaction ends before any mail leaves, so
 * no row is held across an SMTP exchange. A notice is stamped only behind a send that succeeded, re-reading the rows
 * first, and discharges only what the notice reported — the ordinal of the lock it told, the numbers of
 * cleared refusals and of recovery-code uses it counted: a mailer outage never buys silence about a live lock, and a
 * delivery whose stamp then fails is sent again on the next tick, the at-least-once side
 * {@see NotifyLockedIdentities} takes too. A factor deleted in between — a disable, a reset, an erasure — stamps
 * nothing.
 *
 * A persistence fault ends the tick rather than being absorbed per row, for the reason {@see NotifyLockedIdentities}
 * records; the next tick finds the same candidates, as it finds those a spent {@see MailSweepBudget} left. The budget
 * is read before each of a candidate's up to three mails, and the stamp discharges the ones that left before it ran
 * out. An owner with something left untold is put off, for longer each time
 * ({@see \Erpify\Iam\Identity\Domain\NoticeRetryDelay}), and candidates are served in a fresh random order each tick:
 * in a fixed one, an owner whose mailbox hangs for the whole budget would be first whenever they are due.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the directory, the two repositories, the mail, the unit of
 *                                                   work, the clock and the shuffle are the participants of one sweep
 */
final readonly class NotifySecondStepNotices
{
    public function __construct(
        private SecondStepNoticeDirectory $directory,
        private UserRepository $users,
        private TotpFactorRepository $factors,
        private SendSecondStepNoticeEmailBestEffort $sender,
        private TransactionManager $transactionManager,
        private Clock $clock,
        private Randomizer $randomizer,
    ) {
    }

    public function notifyOwners(): void
    {
        $now = $this->clock->now();
        $budget = MailSweepBudget::startingNow($this->clock);

        foreach ($this->randomizer->shuffleArray($this->directory->owedNotices()) as $userId) {
            $this->notify($userId, $now, $budget);

            if ($budget->refusedASend()) {
                return;
            }
        }
    }

    private function notify(string $userId, DateTimeImmutable $now, MailSweepBudget $budget): void
    {
        $owed = $this->owedTo($userId, $now);

        if (!$owed instanceof OwedSecondStepNotice || !$budget->allowsAnotherSend()) {
            return;
        }

        $owner = new MailRecipient($userId, $owed->owner->email());
        $mail = $this->sender;
        $uses = $owed->recoveryCodesUsed;
        $ownerTold = $owed->owesLockNotice()
            && $budget->allowsAnotherSend()
            && $this->tellOwnerOfTheLock($owed, $owner);
        // The lifted lock's mail already told its owner the wrong codes the lifting code cleared.
        $clearedTold = $ownerTold ? $owed->clearedFailures : 0;

        if (!$owed->owedLockWasLifted()) {
            $clearedTold = $this->toldCount(
                $owed->clearedFailures,
                $budget,
                static fn (): bool => $mail->sendClearedFailuresNotice($owner),
            );
        }

        $told = new OwedSecondStepNotice(
            $owed->owner,
            $owed->factorId,
            $ownerTold ? $owed->noticedLock : null,
            $clearedTold,
            $this->toldCount($uses, $budget, static fn (): bool => $mail->sendRecoveryCodeUsedNotice($owner, $uses)),
            $owed->lockLifted,
        );

        $this->stamp($userId, $now, $told, $owed->owesMoreThan($told));
    }

    /**
     * `$owed` when something is owed and its notice left within the budget, zero otherwise: the number the stamp may
     * discharge.
     *
     * @param Closure(): bool $send
     */
    private function toldCount(int $owed, MailSweepBudget $budget, Closure $send): int
    {
        return 0 < $owed && $budget->allowsAnotherSend() && $send() ? $owed : 0;
    }

    /**
     * The identity and which notices it is owed, read under its rows' locks; `null` when it owes none, when a failure
     * has put them off past `$now`, or when it is gone.
     */
    private function owedTo(string $userId, DateTimeImmutable $now): ?OwedSecondStepNotice
    {
        return $this->transactionManager->transactional(function () use ($userId, $now): ?OwedSecondStepNotice {
            $user = $this->users->findByIdForUpdate($userId);
            $factor = $user instanceof User ? $this->factors->findByUserIdForUpdate($userId) : null;

            if (!$user instanceof User || !$factor instanceof TotpFactor || $factor->holdsNoticesAt($now)) {
                return null;
            }

            $owed = new OwedSecondStepNotice(
                $user,
                $factor->getId() ?? throw new LogicException('A persisted factor must have an id.'),
                $factor->untoldLock(),
                $factor->clearedFailuresPendingNotice(),
                $factor->recoveryCodesUsedPendingNotice(),
                !$factor->isSecondStepLocked(),
            );

            return $owed->owesAnyNotice() ? $owed : null;
        });
    }

    /**
     * Discharges what was told and nothing more: the lock stamp lands only on the lock that was noticed, and the
     * cleared refusals and recovery-code uses are reduced by the numbers reported, so any counted since stay owed;
     * and only on the factor the notice was read from, never on one enrolled in its place since. `$incomplete` when
     * something was left untold, by a send that failed or by the budget that ran out behind one: the next try is then
     * put off, for longer each time.
     *
     * @SuppressWarnings("PHPMD.BooleanArgumentFlag") whether all of it was told
     */
    private function stamp(string $userId, DateTimeImmutable $now, OwedSecondStepNotice $told, bool $incomplete): void
    {
        $this->transactionManager->transactional(function () use ($userId, $now, $told, $incomplete): void {
            $factor = $this->users->findByIdForUpdate($userId) instanceof User
                ? $this->factors->findByUserIdForUpdate($userId)
                : null;

            if (!$factor instanceof TotpFactor || $factor->getId() !== $told->factorId) {
                return;
            }

            if (null !== $told->noticedLock) {
                $factor->markLockNoticeSent($told->noticedLock, $now);
            }

            if ($told->owesClearedFailuresNotice()) {
                $factor->markClearedFailuresNoticeSent($told->clearedFailures, $now);
            }

            if ($told->owesRecoveryCodeNotice()) {
                $factor->markRecoveryCodeNoticeSent($told->recoveryCodesUsed, $now);
            }

            $incomplete ? $factor->recordUndeliveredNotice($now) : $factor->recordNoticesDelivered();

            $this->factors->save($factor);
        });
    }

    /**
     * The owner's notice of the lock. A lock a recovery code lifted before this tick is told in the past tense, and
     * that one mail also tells the wrong codes the lifting code cleared — they are the lock's own refusals — so the
     * owner gets one mail for the event rather than a lock notice and a cleared-refusals notice about the same codes.
     */
    private function tellOwnerOfTheLock(OwedSecondStepNotice $owed, #[SensitiveParameter] MailRecipient $owner): bool
    {
        return $owed->owedLockWasLifted()
            ? $this->sender->sendLiftedLockNotice($owner)
            : $this->sender->sendLockNotice($owner);
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Closure;
use DateInterval;
use DateTimeImmutable;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\MailRecipient;
use Erpify\Iam\Identity\Domain\Repository\UntoldLockoutDirectory;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Random\Randomizer;
use SensitiveParameter;

/**
 * Tells the owner of each identity whose sign-in locked, once per day at most: in the present tense while the lock
 * holds, in the past tense when it lapsed or was lifted first.
 *
 * **It runs from a maintenance tick and never from a request, and that placement is the security property.**
 * Doing this work on the failing login would make the tenth attempt against a resolved identity cost an SMTP
 * round trip while an unknown address returned immediately — a timing oracle against the pre-identity
 * indistinguishability invariant (ADR docs/adr/identity-invitation-lifecycle.md D10). Moving it off the
 * request closes that channel by construction, rather than by a latency property some later listener could
 * erode without anything going red.
 *
 * The notice is detective: it reports the lock and grants nothing. See {@see AccountLockedEmailSender} for
 * why its channel forbids it from carrying anything exercisable.
 *
 * The DELIVERY is projected onto the `security` audit surface by {@see RecordLockoutNoticeAuditBestEffort},
 * alongside but distinct from {@see RecordLockoutAuditBestEffort}'s row for the TRIP: that row answers "the
 * lock was set", this one answers "the owner was actually told" — a mailer outage or a suppressed retry
 * inside the window leaves the first true and the second silent, which is exactly the gap an operator
 * investigating a live lockout needs to see. Kept as its own collaborator rather than inlined here for the
 * same reason {@see RecordLockoutAuditBestEffort} is split from {@see LoginAttemptRegistrar}: the sweep's own
 * orchestration and its audit projection are separate concerns with separate failure shapes, and folding both
 * into one class pushed it past the object-coupling threshold.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the read model, the row, the mail and its evidence, under one budget
 */
final readonly class NotifyLockedIdentities
{
    /**
     * How long one notice suppresses the next for the same identity. A sustained attack re-locks the account
     * every fifteen minutes, so the lock's own duration would be a mail every quarter hour at the attacker's
     * choosing — the budget is what stops the control becoming the amplifier.
     */
    private const string NOTICE_INTERVAL = 'P1D';

    public function __construct(
        private UntoldLockoutDirectory $directory,
        private UserRepository $users,
        private SendAccountLockedEmailBestEffort $sender,
        private Clock $clock,
        private RecordLockoutNoticeAuditBestEffort $noticeAudit,
        private Randomizer $randomizer,
        private TransactionManager $transactions,
    ) {
    }

    /**
     * **One `now` for the whole sweep**, read once and used for the staleness cutoff, for the tense of the notice and
     * for the stamp, so a sweep that straddles a suppression boundary judges every row alike. The wall-clock
     * {@see MailSweepBudget} is the one exception, read before each send: the first send it refuses ends the tick, and
     * the owners left are not reached and stay unstamped.
     *
     * **What is owed is the lockout counted, not the lock**, so one the budget leaves behind, or a mail server that is
     * down for longer than the lock lasts, delays the notice and never loses it. A failed send is put off for longer
     * each time ({@see \Erpify\Iam\Identity\Domain\NoticeRetryDelay}), and the owners are served in a fresh random
     * order each tick: in a fixed one, an owner whose mailbox hangs for the whole budget would be first whenever they
     * are due and nobody behind them would be told.
     */
    public function notifyLockedOwners(): void
    {
        $now = $this->clock->now();
        $staleFrom = $now->sub(new DateInterval(self::NOTICE_INTERVAL));
        $budget = MailSweepBudget::startingNow($this->clock);

        foreach ($this->randomizer->shuffleArray($this->directory->lockouts()) as $userId) {
            $this->notifyOwner($userId, $now, $staleFrom, $budget);

            if ($budget->refusedASend()) {
                return;
            }
        }
    }

    /**
     * **A persistence fault ends the tick rather than being absorbed per row, and that is measured rather
     * than chosen.** Doctrine's `UnitOfWork::commit()` closes the EntityManager from its `finally` whenever
     * the commit did not succeed, so once one `save()` has failed every later `findById()` in the same tick
     * throws on a closed manager. A per-row `catch` would therefore not keep the sweep alive: it would log
     * "the sweep continues" once per remaining identity while the sweep was already dead — an operator
     * reading a stream of survivable warnings for an unsurvivable fault.
     *
     * Letting it leave is what makes it visible. The scheduler transport neither retries nor routes to
     * `failed`, so Messenger logs the throw at `critical` and Sentry captures it — the same asymmetry
     * {@see \Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance\ReconcilePersonReferencesHandler}
     * takes, where a control that cannot run is an engineering fault rather than a domain outcome. Stopping
     * stamps nothing that was not sent, so the next tick finds the same candidates five minutes later.
     *
     * The one failure that genuinely is per-row is the send, and it never reaches here — the mailer sits
     * behind {@see SendAccountLockedEmailBestEffort}, which swallows it and reports `false`.
     *
     * **A GDPR erasure racing this method writes no row naming its subject.** An erasure deleting this identity
     * while the mail is in flight leaves no row to stamp. What keeps the notice's audit row from then naming the
     * erased subject is not here but in {@see RecordLockoutNoticeAuditBestEffort}, which writes under the subject's
     * `identity_user` row lock and finds the row gone. The mail itself may still have gone out in that span — to the address of a person being
     * erased, about a lock on their account — which is a notification, not a record, and leaves nothing behind in
     * this application.
     */
    private function notifyOwner(
        string $userId,
        DateTimeImmutable $now,
        DateTimeImmutable $staleFrom,
        MailSweepBudget $budget,
    ): void {
        $user = $this->users->findById($userId);

        $lockout = $user?->lockoutOwedToOwner($now, $staleFrom);

        if (!$user instanceof User || null === $lockout) {
            return;
        }

        if (!$budget->allowsAnotherSend()) {
            return;
        }

        $lockedUntil = $user->lockedUntil();

        if (!$this->tell($user, new MailRecipient($userId, $user->email()), $now)) {
            $this->stamp($userId, static fn (User $current) => $current->recordUndeliveredLockoutNotice($now));

            return;
        }

        // Stamped only behind a send that reported success, so a mailer outage never buys a day of
        // silence about a live lockout. The converse — a delivery whose stamp then fails — re-sends on
        // the next tick, which is the at-least-once side this deliberately takes.
        $this->stamp($userId, static fn (User $current) => $current->markLockoutNotified($lockout, $now));

        // Reported AFTER the stamp already committed, so a lost audit projection can never look like the
        // notification itself failed — the mail already sent, and the suppression window already stands.
        $this->noticeAudit->record($userId, $lockedUntil);
    }

    /**
     * Read again under the row's lock, because the mail takes as long as the mail server does: a deactivation or
     * another lockout committed meanwhile is what the outcome is written onto, never the state read before the send.
     *
     * @param Closure(User): void $outcome
     */
    private function stamp(string $userId, Closure $outcome): void
    {
        $this->transactions->transactional(function () use ($userId, $outcome): void {
            $current = $this->users->findByIdForUpdate($userId);

            if (!$current instanceof User) {
                return;
            }

            $outcome($current);
            $this->users->save($current);
        });
    }

    private function tell(User $user, #[SensitiveParameter] MailRecipient $owner, DateTimeImmutable $now): bool
    {
        return $user->isLockedAt($now)
            ? $this->sender->send($owner)
            : $this->sender->sendPastLockNotice($owner, $user->latestLockoutAt());
    }
}

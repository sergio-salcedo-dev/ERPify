<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use DateInterval;
use DateTimeImmutable;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Repository\AdministratorAddressBook;
use Erpify\Iam\Identity\Domain\Repository\PrivilegedLockoutDirectory;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Shared\Clock\Domain\Clock;

/**
 * Alerts every other active administrator when an identity holding `ADMIN` was locked out of signing in, at most once
 * per locked identity per day. The owner of the locked identity is told by {@see NotifyLockedIdentities}; this is the
 * second audience, because an administrator's account is the one whose takeover owns the back-office.
 *
 * **From the maintenance tick, never from the failing sign-in**, for the reason {@see NotifyLockedIdentities} gives:
 * mail work on the tenth attempt against a resolved identity would be a timing oracle. The failing attempt only
 * stamps the lockout on the identity's own row, in the write the lock already takes
 * ({@see User::recordFailedAttempt()}), and that stamp is what this sweep reads.
 *
 * **What is owed outlives the lock.** The obligation is the stamp, not the lock, so an unlock, a password reset, a
 * redeemed recovery secret or a password change that lifts the lock before the tick does not retire the alert.
 *
 * **Recipients** are {@see AdministratorAddressBook}'s: every `ACTIVE` administrator but the locked one, an
 * administrator whose own sign-in is locked included — filtering on `locked_until` would let whoever locks the others
 * out choose who hears about it. The mail names no account and carries nothing exercisable.
 *
 * The window is stamped behind a send that reached at least one administrator, so a mailer outage never buys a day of
 * silence; a delivery whose stamp then fails is sent again on the next tick, the at-least-once side
 * {@see NotifyLockedIdentities} takes too. With no other active administrator nobody can be told, and the obligation
 * is discharged rather than kept for an administrator appointed later. A lockout tripped inside the window stays owed,
 * so the first tick after the window reports it. A persistence fault ends the tick, for the reason
 * {@see NotifyLockedIdentities} records; the next tick finds the same candidates.
 *
 * A delivered alert is recorded `ACCOUNT_LOCKOUT_ADMINISTRATORS_ALERTED` on the locked identity's resource
 * ({@see RecordLockoutNoticeAuditBestEffort}), so an operator reads in the trail that the other administrators were
 * told, as `ACCOUNT_LOCKOUT_NOTIFIED` says the owner was.
 */
final readonly class AlertAdministratorsOfLockouts
{
    /**
     * How long one alert suppresses the next about the same identity. A sustained attack re-locks the account every
     * fifteen minutes, and every alert goes to every administrator, so the lock's own rhythm would let an attacker
     * mail the whole back-office at will.
     */
    private const string ALERT_INTERVAL = 'P1D';

    public function __construct(
        private PrivilegedLockoutDirectory $lockouts,
        private UserRepository $users,
        private AdministratorAddressBook $administrators,
        private SendAccountLockedEmailBestEffort $sender,
        private RecordLockoutNoticeAuditBestEffort $audit,
        private Clock $clock,
    ) {
    }

    /**
     * One `now` for the whole sweep, for the reason {@see NotifyLockedIdentities::notifyLockedOwners()} gives, and a
     * {@see MailSweepBudget} past which the candidates left wait, still owed, for the next tick.
     */
    public function alertAdministrators(): void
    {
        $now = $this->clock->now();
        $staleFrom = $now->sub(new DateInterval(self::ALERT_INTERVAL));
        $budget = MailSweepBudget::startingNow($this->clock);

        foreach ($this->lockouts->owedAlerts() as $userId) {
            if (!$budget->allowsAnother()) {
                return;
            }

            $this->alert($userId, $now, $staleFrom);
        }
    }

    /**
     * Read without a row lock and stamped by a write of the two columns only this sweep writes, as
     * {@see NotifyLockedIdentities} does: a failing sign-in racing it writes the lockout columns, never these, and the
     * stamp discharges the lockout this alert read, by its ordinal — a lockout tripped while it was in flight, in the
     * same second or not, stays owed.
     *
     * Every recipient is sent to, a failed send included, so one dead mailbox never keeps the others from hearing.
     */
    private function alert(string $userId, DateTimeImmutable $now, DateTimeImmutable $staleFrom): void
    {
        $user = $this->users->findById($userId);

        if (!$user instanceof User) {
            return;
        }

        $reported = $user->lockoutOwedToAdministrators($staleFrom);

        if (null === $reported) {
            return;
        }

        $recipients = $this->administrators->activeAdministratorsOtherThan($userId);
        $reached = 0;

        foreach ($recipients as $recipient) {
            if ($this->sender->sendAdministratorAlert($recipient)) {
                ++$reached;
            }
        }

        if ([] !== $recipients && 0 === $reached) {
            return;
        }

        $user->markAdministratorsAlertedOfLockout($reported, $now);

        $this->users->save($user);

        // After the stamp committed, as the owner's notice is recorded: a lost row never looks like a lost alert.
        if (0 < $reached) {
            $this->audit->recordAdministratorsAlerted($userId);
        }
    }
}

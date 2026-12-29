<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use DateInterval;
use DateTimeImmutable;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\MailRecipient;
use Erpify\Iam\Identity\Domain\Repository\AdministratorAddressBook;
use Erpify\Iam\Identity\Domain\Repository\PrivilegedLockoutDirectory;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Organization\Membership\Application\FindUserOrganizationId;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Tenancy\Application\OrganizationScope;
use Random\Randomizer;
use SensitiveParameter;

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
 * **Recipients** are {@see AdministratorAddressBook}'s, asked inside the organization the locked person belongs to:
 * every `ACTIVE` administrator of it but the locked one, an
 * administrator whose own sign-in is locked included — filtering on `locked_until` would let whoever locks the others
 * out choose who hears about it. The mail names no account and carries nothing exercisable.
 *
 * The window is stamped behind a send that reached at least one administrator, so a mailer outage never buys a day of
 * silence; a delivery whose stamp then fails is sent again on the next tick, the at-least-once side
 * {@see NotifyLockedIdentities} takes too. With no other active administrator, or no organization at all, nobody can be
 * told, and the obligation is discharged rather than kept for an administrator appointed later. A lockout tripped
 * inside the window stays owed, so the first tick after the window reports it. A persistence fault ends the tick, for
 * the reason {@see NotifyLockedIdentities} records; the next tick finds the same candidates.
 *
 * **Served in a fresh random order each tick.** A candidate whose alert reaches nobody is stamped with nothing and
 * backed off by nothing, so in a fixed order one whose recipients hang until the {@see MailSweepBudget} is spent would
 * be first again on every tick, and every lockout behind it would wait for ever. Shuffled, it spends one tick's budget
 * now and then rather than all of them.
 *
 * A delivered alert is recorded `ACCOUNT_LOCKOUT_ADMINISTRATORS_ALERTED` on the locked identity's resource
 * ({@see RecordLockoutNoticeAuditBestEffort}), so an operator reads in the trail that the other administrators were
 * told, as `ACCOUNT_LOCKOUT_NOTIFIED` says the owner was.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the candidates, whose organization each is of, the mail, the audit
 *                                                   and the budget, one collaborator each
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
        private FindUserOrganizationId $organizations,
        private OrganizationScope $scope,
        private SendAccountLockedEmailBestEffort $sender,
        private RecordLockoutNoticeAuditBestEffort $audit,
        private Clock $clock,
        private Randomizer $randomizer,
    ) {
    }

    /**
     * One `now` for the whole sweep, for the reason {@see NotifyLockedIdentities::notifyLockedOwners()} gives, and a
     * {@see MailSweepBudget} read before each send: the first send it refuses ends the tick, and the candidates left
     * wait, still owed, for the next one.
     */
    public function alertAdministrators(): void
    {
        $now = $this->clock->now();
        $staleFrom = $now->sub(new DateInterval(self::ALERT_INTERVAL));
        $budget = MailSweepBudget::startingNow($this->clock);

        foreach ($this->randomizer->shuffleArray($this->lockouts->owedAlerts()) as $userId) {
            $this->alert($userId, $now, $staleFrom, $budget);

            if ($budget->refusedASend()) {
                return;
            }
        }
    }

    /**
     * Read without a row lock and stamped by a write of the two columns only this sweep writes, as
     * {@see NotifyLockedIdentities} does: a failing sign-in racing it writes the lockout columns, never these, and the
     * stamp discharges the lockout this alert read, by its ordinal — a lockout tripped while it was in flight, in the
     * same second or not, stays owed.
     *
     * Every recipient is sent to, a failed send included, so one dead mailbox never keeps the others from hearing —
     * until the budget refuses a send. What was sent by then is the outcome: reaching anyone discharges the lockout,
     * reaching nobody leaves it owed.
     */
    private function alert(
        string $userId,
        DateTimeImmutable $now,
        DateTimeImmutable $staleFrom,
        MailSweepBudget $budget,
    ): void {
        $user = $this->users->findById($userId);

        if (!$user instanceof User) {
            return;
        }

        $reported = $user->lockoutOwedToAdministrators($staleFrom);

        if (null === $reported) {
            return;
        }

        $organizationId = $this->organizations->of($userId);

        if (null === $organizationId) {
            $this->tell([], $user, $reported, $now, $budget);

            return;
        }

        $this->scope->within($organizationId, fn () => $this->tell(
            $this->administrators->activeAdministratorsOtherThan($userId),
            $user,
            $reported,
            $now,
            $budget,
        ));
    }

    /**
     * @param list<MailRecipient> $recipients
     */
    private function tell(
        #[SensitiveParameter]
        array $recipients,
        User $user,
        int $reported,
        DateTimeImmutable $now,
        MailSweepBudget $budget,
    ): void {
        $reached = 0;

        foreach ($recipients as $recipient) {
            if (!$budget->allowsAnotherSend()) {
                break;
            }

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
            $this->audit->recordAdministratorsAlerted((string) $user->getId());
        }
    }
}

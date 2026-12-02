<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use DateTimeImmutable;
use Erpify\Iam\Identity\Domain\Entity\OwedAdministratorAlert;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Enum\AdministratorAlertKind;
use Erpify\Iam\Identity\Domain\Repository\AdministratorAddressBook;
use Erpify\Iam\Identity\Domain\Repository\OwedAdministratorAlertRepository;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\Clock;
use SensitiveParameter;

/**
 * Delivers the alerts the other active administrators are owed ({@see OwedAdministratorAlert}), from the identity
 * maintenance tick: a second step that locked, and the administrative reset of an `ADMIN`'s factor. The act that
 * owes each one wrote its row in its own transaction, so nothing it does afterwards — a recovery code lifting the
 * lock, a disable or a reset deleting the factor, a fault after its commit — can lose the alert.
 *
 * **Recipients** are {@see AdministratorAddressBook}'s: every `ACTIVE` administrator but the identity the alert is
 * about, a locked one included, the acting administrator of a reset included (owner, 2026-11-30). The mail names no
 * account and carries nothing exercisable. **A second-step lock is alerted only while its identity holds `ADMIN`**,
 * read here, at delivery: the refusal that locked does the same work for every identity, and a lock is lifted only
 * by a recovery code or a reset, so it cannot be amplified. A reset was decided privileged by the act that owed it.
 *
 * **One row, one outcome.** A delivery that reached at least one administrator discharges the row and records the
 * kind's own action on the identity ({@see RecordLockoutNoticeAuditBestEffort}), after the discharge committed, as
 * the sign-in alert does; a delivery that reached nobody counts an attempt and puts the row off
 * ({@see OwedAdministratorAlert::recordFailedDelivery()}); an alert nobody can be told — no other active
 * administrator, an identity no longer privileged or gone — is discharged with no row. A discharge whose delete then
 * fails leaves the row due, so the next tick sends it again: at least once, the side every sweep here takes.
 *
 * Rows are served earliest due first, at most {@see BATCH} a tick and within a {@see MailSweepBudget}, so one that
 * keeps failing moves behind the others instead of being retried ahead of them. A persistence fault ends the tick,
 * for the reason {@see NotifyLockedIdentities} records.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the rows, the identity, the address book, the mail, the audit and
 *                                                   the clock are the participants of one sweep
 */
final readonly class DeliverOwedAdministratorAlerts
{
    /** The most rows one tick reads; the rest are due on the next. */
    public const int BATCH = 100;

    public function __construct(
        private OwedAdministratorAlertRepository $alerts,
        private UserRepository $users,
        private AdministratorAddressBook $administrators,
        private SendSecondStepNoticeEmailBestEffort $sender,
        private RecordLockoutNoticeAuditBestEffort $audit,
        private Clock $clock,
    ) {
    }

    public function deliver(): void
    {
        $now = $this->clock->now();
        $budget = MailSweepBudget::startingNow($this->clock);

        foreach ($this->alerts->due($now, self::BATCH) as $alert) {
            if (!$budget->allowsAnother()) {
                return;
            }

            $this->deliverOne($alert, $now);
        }
    }

    /**
     * Every recipient is sent to, a failed send included, so one dead mailbox never keeps the others from hearing.
     */
    private function deliverOne(OwedAdministratorAlert $alert, DateTimeImmutable $now): void
    {
        $userId = $alert->userId();
        $subject = $this->users->findById($userId);

        if (!$subject instanceof User || !$this->stillOwed($alert, $subject)) {
            $this->alerts->remove($alert);

            return;
        }

        $recipients = $this->administrators->activeAdministratorsOtherThan($userId);
        $reached = 0;

        foreach ($recipients as $recipient) {
            if ($this->send($alert->kind(), $recipient)) {
                ++$reached;
            }
        }

        if ([] !== $recipients && 0 === $reached) {
            $alert->recordFailedDelivery($now);
            $this->alerts->save($alert);

            return;
        }

        $this->alerts->remove($alert);

        if (0 < $reached) {
            $this->audit->recordAdministratorsAlertedOf($alert->kind(), $userId);
        }
    }

    private function stillOwed(OwedAdministratorAlert $alert, User $subject): bool
    {
        return AdministratorAlertKind::FactorReset === $alert->kind()
            || \in_array(Role::ADMIN, $subject->roles(), true);
    }

    private function send(AdministratorAlertKind $kind, #[SensitiveParameter] string $recipient): bool
    {
        return match ($kind) {
            AdministratorAlertKind::SecondStepLock => $this->sender->sendAdministratorAlert($recipient),
            AdministratorAlertKind::FactorReset => $this->sender->sendFactorResetAdministratorAlert($recipient),
        };
    }
}

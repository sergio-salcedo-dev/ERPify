<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use DateTimeImmutable;
use Erpify\Iam\Identity\Domain\Entity\OwedAdministratorAlert;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Enum\AdministratorAlertKind;
use Erpify\Iam\Identity\Domain\MailRecipient;
use Erpify\Iam\Identity\Domain\Repository\AdministratorAddressBook;
use Erpify\Iam\Identity\Domain\Repository\OwedAdministratorAlertRepository;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Organization\Membership\Application\FindUserOrganizationId;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Tenancy\Application\OrganizationScope;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Throwable;

/**
 * Delivers the alerts the other active administrators are owed ({@see OwedAdministratorAlert}), from the identity
 * maintenance tick: a second step that locked, and the administrative reset of an `ADMIN`'s factor. The act that
 * owes each one wrote its row in its own transaction, so nothing it does afterwards — a recovery code lifting the
 * lock, a disable or a reset deleting the factor, a fault after its commit — can lose the alert.
 *
 * **Recipients** are {@see AdministratorAddressBook}'s, asked inside the organization the person the alert is about
 * belongs to: every `ACTIVE` administrator of it but that person, a locked one included, the acting administrator of a
 * reset included (owner, 2026-11-30). The mail names no account and carries nothing exercisable. **A second-step lock
 * is alerted only while its identity holds `ADMIN`**, read here, at delivery: the refusal that locked does the same
 * work for every identity, and a lock is lifted only by a recovery code or a reset, so it cannot be amplified. A reset
 * was decided privileged by the act that owed it.
 *
 * **One row, one outcome.** A delivery that reached at least one administrator discharges the row and records the
 * kind's own action on the identity ({@see RecordLockoutNoticeAuditBestEffort}), after the discharge committed, as
 * the sign-in alert does; a delivery that reached nobody counts an attempt and puts the row off
 * ({@see OwedAdministratorAlert::recordFailedDelivery()}); an alert nobody can be told — no other active
 * administrator, a person of no organization, an identity no longer privileged or gone — is discharged with no row. A
 * discharge whose delete then fails leaves the row due, so the next tick sends it again: at least once, the side every
 * sweep here takes.
 *
 * Rows are served earliest due first, at most {@see BATCH} a tick, so one that keeps failing moves behind the others
 * instead of being retried ahead of them. **Every send is within a {@see MailSweepBudget}**, read before it: a row the
 * budget cut short after reaching someone is discharged, one it cut short before reaching anyone is put off like any
 * delivery that reached nobody, one it refused before its first send is left untouched, and the first refusal ends
 * the tick.
 *
 * **A row whose delivery throws is put off, not allowed to end the tick.** Rows are served in a stable order, so a
 * row that fails the same way on every attempt — an identity that no longer hydrates, a fault reading the address
 * book for it — would otherwise be first on every tick and hold every alert behind it. It is reported on the
 * `observability` channel by its exception's class alone (the message could carry an address), and put off by the
 * same backoff as a delivery that reached nobody, so it falls behind the others. **The one fault that still ends the
 * tick is a row that cannot even be put off**: that save is the write every later row would need too, and once it
 * fails — a failed flush closes Doctrine's unit of work, as {@see NotifyLockedIdentities} records — the original
 * fault leaves the sweep.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the rows, the identity, the address book, the mail, the audit,
 *                                                   the clock and the report are the participants of one sweep
 */
final readonly class DeliverOwedAdministratorAlerts
{
    /** The most rows one tick reads; the rest are due on the next. */
    public const int BATCH = 100;

    public function __construct(
        private OwedAdministratorAlertRepository $alerts,
        private UserRepository $users,
        private AdministratorAddressBook $administrators,
        private FindUserOrganizationId $organizations,
        private OrganizationScope $scope,
        private SendSecondStepNoticeEmailBestEffort $sender,
        private RecordLockoutNoticeAuditBestEffort $audit,
        private Clock $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function deliver(): void
    {
        $now = $this->clock->now();
        $budget = MailSweepBudget::startingNow($this->clock);

        foreach ($this->alerts->due($now, self::BATCH) as $alert) {
            try {
                $this->deliverOne($alert, $now, $budget);
            } catch (Throwable $throwable) {
                $this->putOff($alert, $now, $throwable);
            }

            if ($budget->refusedASend()) {
                return;
            }
        }
    }

    private function deliverOne(OwedAdministratorAlert $alert, DateTimeImmutable $now, MailSweepBudget $budget): void
    {
        $userId = $alert->userId();
        $subject = $this->users->findById($userId);

        if (!$subject instanceof User || !$this->stillOwed($alert, $subject)) {
            $this->alerts->remove($alert);

            return;
        }

        $organizationId = $this->organizations->of($userId);

        if (null === $organizationId) {
            $this->alerts->remove($alert);

            return;
        }

        $this->scope->within($organizationId, fn () => $this->deliverTo(
            $this->administrators->activeAdministratorsOtherThan($userId),
            $alert,
            $now,
            $budget,
        ));
    }

    /**
     * @param list<MailRecipient> $recipients
     */
    private function deliverTo(
        #[SensitiveParameter]
        array $recipients,
        OwedAdministratorAlert $alert,
        DateTimeImmutable $now,
        MailSweepBudget $budget,
    ): void {
        $reached = $this->sendTo($recipients, $alert->kind(), $budget);

        if (null === $reached) {
            // Refused before its first send: nothing was tried, so nothing is counted.
            return;
        }

        if ([] !== $recipients && 0 === $reached) {
            $alert->recordFailedDelivery($now);
            $this->alerts->save($alert);

            return;
        }

        $this->alerts->remove($alert);

        if (0 < $reached) {
            $this->audit->recordAdministratorsAlertedOf($alert->kind(), $alert->userId());
        }
    }

    /**
     * Every recipient is sent to, a failed send included, so one dead mailbox never keeps the others from hearing —
     * until the budget refuses a send.
     *
     * @param list<MailRecipient> $recipients
     *
     * @return int|null how many were reached, or `null` when the budget refused the very first send
     */
    private function sendTo(array $recipients, AdministratorAlertKind $kind, MailSweepBudget $budget): ?int
    {
        $reached = 0;

        foreach ($recipients as $position => $recipient) {
            if (!$budget->allowsAnotherSend()) {
                return 0 === $position ? null : $reached;
            }

            if ($this->send($kind, $recipient)) {
                ++$reached;
            }
        }

        return $reached;
    }

    /**
     * Puts off a row whose delivery threw, after reporting the fault's class — never its message, never the row's
     * identity. The report is guarded because a sink failing its own write must not end the tick either.
     */
    private function putOff(OwedAdministratorAlert $alert, DateTimeImmutable $now, Throwable $throwable): void
    {
        try {
            $this->logger->error(
                "An administrators' owed alert could not be delivered; it is put off to a later tick.",
                ['exception_class' => $throwable::class],
            );
        } catch (Throwable) {
            // The line is lost with its sink; the row is still put off below.
        }

        try {
            $alert->recordFailedDelivery($now);
            $this->alerts->save($alert);
        } catch (Throwable) {
            throw $throwable;
        }
    }

    private function stillOwed(OwedAdministratorAlert $alert, User $subject): bool
    {
        return AdministratorAlertKind::FactorReset === $alert->kind()
            || \in_array(Role::ADMIN, $subject->roles(), true);
    }

    private function send(AdministratorAlertKind $kind, #[SensitiveParameter] MailRecipient $recipient): bool
    {
        return match ($kind) {
            AdministratorAlertKind::SecondStepLock => $this->sender->sendAdministratorAlert($recipient),
            AdministratorAlertKind::FactorReset => $this->sender->sendFactorResetAdministratorAlert($recipient),
        };
    }
}

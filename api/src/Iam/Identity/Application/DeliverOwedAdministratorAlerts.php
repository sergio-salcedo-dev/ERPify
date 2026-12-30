<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use DateTimeImmutable;
use Erpify\Iam\Identity\Domain\Entity\OwedAdministratorAlert;
use Erpify\Iam\Identity\Domain\Enum\AdministratorAlertKind;
use Erpify\Iam\Identity\Domain\MailRecipient;
use Erpify\Iam\Identity\Domain\Repository\AdministratorAddressBook;
use Erpify\Iam\Identity\Domain\Repository\OwedAdministratorAlertRepository;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Tenancy\Application\OrganizationScope;
use Psr\Log\LoggerInterface;
use Random\Randomizer;
use SensitiveParameter;
use Throwable;

/**
 * Delivers the alerts the active administrators of an organization are owed ({@see OwedAdministratorAlert}), from the
 * identity maintenance tick: an administrator's sign-in that locked, a second step that locked, and the administrative
 * reset of an `ADMIN`'s factor. What owes each one wrote its row in its own transaction, so nothing done afterwards — a
 * recovery code lifting the lock, a disable or a reset deleting the factor, a fault after its commit — can lose it.
 *
 * **Each alert is one organization's**, and everything about it happens acting for that one: who is told, and the row
 * of the trail. **One that names no organization is given its own** ({@see self::giveOrganizations()}): one alert for
 * each organization it concerns, in one transaction, whatever the mail of the tick spent. It comes after the alerts
 * that name theirs, so a write that fails there stops none of those, and what it gives is delivered in the same tick if
 * there is time and by turns in the next one if not. The refusal that locks a second step names none, because it does
 * the same work for every identity and asking there would tell an administrator's from anybody else's.
 *
 * **Organizations take turns.** One that owes many alerts, or whose mail host answers slowly, delays its own and not
 * another's: each has one alert delivered before any has a second, in a fresh order each tick, and while another is
 * waiting a turn sends for at most {@see TURN}, so none spends the budget of the tick alone. **So a delivery can be cut
 * short**, and which of the administrators it reached is a matter of order: they are taken in a fresh one each time, so
 * a mailbox that never answers does not spend the same turn before the same people.
 *
 * **Recipients** are {@see AdministratorAddressBook}'s: every `ACTIVE` administrator of the organization but the person
 * the alert is about, a locked one included, since filtering on `locked_until` would let whoever locks the others out
 * choose who hears about it; the acting administrator of a reset included (owner, 2026-11-30). The mail names no
 * account and carries nothing exercisable. **A second-step lock is alerted only while the person administers the
 * organization**, read here, at delivery: a lock is lifted only by a recovery code or a reset, so it cannot be
 * amplified. The other two were decided privileged when they were owed, and hold while the person is a member at all.
 *
 * **One row, one outcome.** A delivery that reached at least one administrator discharges the row and records the
 * kind's own action on the identity ({@see RecordLockoutNoticeAuditBestEffort}), after the discharge committed; a
 * delivery that reached nobody counts an attempt and puts the row off
 * ({@see OwedAdministratorAlert::recordFailedDelivery()}); an alert nobody can be told — no other active
 * administrator, a person who left the organization, an identity no longer privileged or gone — is discharged with no
 * row. A discharge whose delete then fails leaves the row due, so the next tick sends it again: at least once, the side
 * every sweep here takes.
 *
 * An organization's rows are served earliest due first, at most {@see BATCH} a tick between them all, and as many that
 * named none, so one that keeps failing moves behind the others instead of being retried ahead of them. **Every send is
 * within a {@see MailSweepBudget}**, read before it: a row its turn or the budget cut short after reaching someone is
 * discharged, one cut short before reaching anyone is put off like any delivery that reached nobody, and one refused
 * before its first send is left untouched. The end of a turn passes to the next organization; the end of the budget
 * ends the tick.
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

    /** How long one organization's alert may go on sending while another organization is waiting. */
    public const string TURN = 'PT5S';

    public function __construct(
        private OwedAdministratorAlertRepository $alerts,
        private AlertedOrganizations $organizations,
        private AdministratorAddressBook $administrators,
        private OrganizationScope $scope,
        private TransactionManager $transactions,
        private SendAccountLockedEmailBestEffort $lockedSender,
        private SendSecondStepNoticeEmailBestEffort $sender,
        private RecordLockoutNoticeAuditBestEffort $audit,
        private Clock $clock,
        private LoggerInterface $logger,
        private Randomizer $randomizer,
    ) {
    }

    public function deliver(): void
    {
        $now = $this->clock->now();
        $budget = MailSweepBudget::startingNow($this->clock);

        $this->deliverByTurns($this->alerts->due($now, self::BATCH), $now, $budget);
        $this->deliverByTurns($this->giveOrganizations($now), $now, $budget);
    }

    /**
     * @param list<OwedAdministratorAlert> $alerts each of one organization
     */
    private function deliverByTurns(array $alerts, DateTimeImmutable $now, MailSweepBudget $budget): void
    {
        $turns = $this->turnsOf($alerts);

        foreach ($turns as $position => $alert) {
            $organizationId = (string) $alert->organizationId();
            $anotherWaits = \array_any(
                \array_slice($turns, $position + 1),
                static fn (OwedAdministratorAlert $later): bool => $later->organizationId() !== $organizationId,
            );
            $turn = $anotherWaits ? $budget->turnOf(self::TURN) : $budget;
            $this->deliverIn($organizationId, $alert, $now, $turn);

            if ($turn->refusedASend() && !$budget->allowsAnotherSend()) {
                return;
            }
        }
    }

    /**
     * One alert of each organization, then the second of each, and so on: the organizations in a fresh order, and those
     * of one in the order given.
     *
     * @param list<OwedAdministratorAlert> $alerts
     *
     * @return list<OwedAdministratorAlert>
     */
    private function turnsOf(array $alerts): array
    {
        $byOrganization = [];

        foreach ($alerts as $alert) {
            $byOrganization[(string) $alert->organizationId()][] = $alert;
        }

        $rounds = [];

        foreach ($this->randomizer->shuffleArray(\array_values($byOrganization)) as $ofOne) {
            foreach ($ofOne as $round => $alert) {
                $rounds[$round][] = $alert;
            }
        }

        return \array_merge(...$rounds);
    }

    /** A delivery that throws puts off the alert it was for, and no other one's. */
    private function deliverIn(
        string $organizationId,
        OwedAdministratorAlert $alert,
        DateTimeImmutable $now,
        MailSweepBudget $budget,
    ): void {
        try {
            if ([] === $this->organizations->of($alert)) {
                $this->alerts->remove($alert);

                return;
            }

            $this->scope->within($organizationId, fn () => $this->deliverTo(
                $organizationId,
                $this->randomizer->shuffleArray($this->administrators->activeAdministratorsOtherThan($alert->userId())),
                $alert,
                $now,
                $budget,
            ));
        } catch (Throwable $throwable) {
            $this->putOff($alert, $now, $throwable);
        }
    }

    /**
     * Makes each due alert that names no organization one for each it concerns. They commit together, so a fault
     * between two of them never leaves an organization without its own.
     *
     * @return list<OwedAdministratorAlert> what each organization was given
     */
    private function giveOrganizations(DateTimeImmutable $now): array
    {
        $given = [];

        foreach ($this->alerts->dueOfNoOrganization($now, self::BATCH) as $alert) {
            try {
                $given = [...$given, ...$this->giveTo($this->organizations->of($alert), $alert)];
            } catch (Throwable $throwable) {
                $this->putOff($alert, $now, $throwable);
            }
        }

        return $given;
    }

    /**
     * @param list<string> $organizationIds
     *
     * @return list<OwedAdministratorAlert>
     */
    private function giveTo(array $organizationIds, OwedAdministratorAlert $alert): array
    {
        $first = \array_shift($organizationIds);

        if (null === $first) {
            $this->alerts->remove($alert);

            return [];
        }

        $others = \array_map(
            static fn (string $other): OwedAdministratorAlert => OwedAdministratorAlert::owe(
                $alert->kind(),
                $alert->userId(),
                $other,
            ),
            $organizationIds,
        );

        $this->transactions->transactional(function () use ($alert, $first, $others): void {
            $alert->oweTo($first);
            $this->alerts->save($alert);

            foreach ($others as $other) {
                $this->alerts->owe($other);
            }
        });

        return [$alert, ...$others];
    }

    /**
     * @param list<MailRecipient> $recipients
     */
    private function deliverTo(
        string $organizationId,
        #[SensitiveParameter]
        array $recipients,
        OwedAdministratorAlert $alert,
        DateTimeImmutable $now,
        MailSweepBudget $budget,
    ): void {
        $told = $alert->occurrences();
        $reached = $this->sendTo($recipients, $alert, $budget);

        if (null === $reached) {
            // Refused before its first send: nothing was tried, so nothing is counted.
            return;
        }

        if ([] !== $recipients && 0 === $reached) {
            $alert->recordFailedDelivery($now);
            $this->alerts->save($alert);

            return;
        }

        $this->discharge($alert, $told, $now);

        if (0 < $reached) {
            $this->audit->recordAdministratorsAlertedOf($alert->kind(), $alert->userId(), $organizationId);
        }
    }

    /**
     * Deletes the row unless lockouts were folded into it while the mail was in flight: those were not told, so they
     * stay owed. Read under the row's lock, which the fold takes too, so neither can miss the other.
     */
    private function discharge(OwedAdministratorAlert $alert, int $told, DateTimeImmutable $now): void
    {
        $this->transactions->transactional(function () use ($alert, $told, $now): void {
            $current = $this->alerts->refreshForUpdate($alert);

            if (!$current instanceof OwedAdministratorAlert) {
                return;
            }

            if ($current->discharge($told, $now)) {
                $this->alerts->remove($current);

                return;
            }

            $this->alerts->save($current);
        });
    }

    /**
     * Every recipient is sent to, a failed send included, so one dead mailbox never keeps the others from hearing —
     * until the budget refuses a send.
     *
     * @param list<MailRecipient> $recipients
     *
     * @return int|null how many were reached, or `null` when the budget refused the very first send
     */
    private function sendTo(array $recipients, OwedAdministratorAlert $alert, MailSweepBudget $budget): ?int
    {
        $reached = 0;

        foreach ($recipients as $position => $recipient) {
            if (!$budget->allowsAnotherSend()) {
                return 0 === $position ? null : $reached;
            }

            if ($this->send($alert, $recipient)) {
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

    private function send(OwedAdministratorAlert $alert, #[SensitiveParameter] MailRecipient $recipient): bool
    {
        return match ($alert->kind()) {
            AdministratorAlertKind::SignInLock => $this->lockedSender->sendAdministratorAlert(
                $recipient,
                $alert->occurrences(),
                $alert->lastOccurredAt(),
            ),
            AdministratorAlertKind::SecondStepLock => $this->sender->sendAdministratorAlert($recipient),
            AdministratorAlertKind::FactorReset => $this->sender->sendFactorResetAdministratorAlert($recipient),
        };
    }
}

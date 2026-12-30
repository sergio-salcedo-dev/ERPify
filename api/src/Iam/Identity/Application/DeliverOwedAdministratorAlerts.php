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
use Erpify\Organization\Membership\Application\FindMembershipStanding;
use Erpify\Organization\Membership\Domain\MembershipStanding;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Tenancy\Application\OrganizationScope;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Throwable;

/**
 * Delivers the alerts the active administrators of an organization are owed ({@see OwedAdministratorAlert}), from the
 * identity maintenance tick: an administrator's sign-in that locked, a second step that locked, and the administrative
 * reset of an `ADMIN`'s factor. What owes each one wrote its row in its own transaction, so nothing done afterwards — a
 * recovery code lifting the lock, a disable or a reset deleting the factor, a fault after its commit — can lose it.
 *
 * **Each alert is one organization's**, and everything about it happens acting for that one: who is told, and the row
 * of the trail. **One that names no organization is first given its own** ({@see self::organizationsOf()}): one alert
 * for each organization it concerns, in one transaction. The refusal that locks a second step names none, because it
 * does the same work for every identity and asking there would tell an administrator's from anybody else's.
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
        private FindMembershipStanding $memberships,
        private OrganizationScope $scope,
        private TransactionManager $transactions,
        private SendAccountLockedEmailBestEffort $lockedSender,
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
                $owed = $this->owedBy($alert);
            } catch (Throwable $throwable) {
                $this->putOff($alert, $now, $throwable);

                continue;
            }

            foreach ($owed as $organizationId => $one) {
                $this->deliverIn($organizationId, $one, $now, $budget);

                if ($budget->refusedASend()) {
                    return;
                }
            }
        }
    }

    /** A delivery that throws puts off the alert of the organization it was for, and no other one's. */
    private function deliverIn(
        string $organizationId,
        OwedAdministratorAlert $alert,
        DateTimeImmutable $now,
        MailSweepBudget $budget,
    ): void {
        try {
            $this->scope->within($organizationId, fn () => $this->deliverTo(
                $organizationId,
                $this->administrators->activeAdministratorsOtherThan($alert->userId()),
                $alert,
                $now,
                $budget,
            ));
        } catch (Throwable $throwable) {
            $this->putOff($alert, $now, $throwable);
        }
    }

    /**
     * @return array<string, OwedAdministratorAlert> by organization; none when nobody has to be told any more
     */
    private function owedBy(OwedAdministratorAlert $alert): array
    {
        $standings = $this->users->findById($alert->userId()) instanceof User
            ? $this->memberships->allOf($alert->userId())
            : [];

        $organizationIds = $this->organizationsOf($alert, $standings);

        if ([] === $organizationIds) {
            $this->alerts->remove($alert);

            return [];
        }

        return $this->oneForEach($alert, $organizationIds);
    }

    /**
     * The organizations whose administrators have to hear of it: the one it names, or every one the person is something
     * in that makes the alert theirs.
     *
     * @param array<string, MembershipStanding> $standings
     *
     * @return list<string>
     */
    private function organizationsOf(OwedAdministratorAlert $alert, array $standings): array
    {
        $named = $alert->organizationId();
        $concerned = null === $named ? $standings : \array_intersect_key($standings, [$named => true]);

        return \array_keys(\array_filter($concerned, static fn (MembershipStanding $standing): bool => match (true) {
            AdministratorAlertKind::SecondStepLock === $alert->kind() => $standing->administers(),
            null === $named => $standing->holdsAdministration(),
            default => true,
        }));
    }

    /**
     * The same alert as one row for each of the organizations. They commit together, so a fault between two of them
     * never leaves an organization without its own.
     *
     * @param non-empty-list<string> $organizationIds
     *
     * @return array<string, OwedAdministratorAlert> by organization
     */
    private function oneForEach(OwedAdministratorAlert $alert, array $organizationIds): array
    {
        $named = $alert->organizationId();

        if (null !== $named) {
            return [$named => $alert];
        }

        return $this->transactions->transactional(function () use ($alert, $organizationIds): array {
            $first = \array_shift($organizationIds);
            $alert->oweTo($first);
            $this->alerts->save($alert);
            $owed = [$first => $alert];

            foreach ($organizationIds as $organizationId) {
                $owed[$organizationId] = OwedAdministratorAlert::owe($alert->kind(), $alert->userId(), $organizationId);
                $this->alerts->owe($owed[$organizationId]);
            }

            return $owed;
        });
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

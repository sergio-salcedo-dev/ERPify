<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use DateTimeImmutable;
use Erpify\Iam\Identity\Domain\Entity\OwedAdministratorAlert;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\OwedLockouts;
use Erpify\Iam\Identity\Domain\Repository\OwedAdministratorAlertRepository;
use Erpify\Iam\Identity\Domain\Repository\UnreportedLockoutDirectory;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Organization\Membership\Application\FindMembershipStanding;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Random\Randomizer;

/**
 * Turns each sign-in lockout into what is owed about it: one alert ({@see OwedAdministratorAlert}) to every
 * organization the locked person is an active administrator of, no oftener than
 * {@see \Erpify\Iam\Identity\Domain\LockoutAlertPace} allows, and nothing for anybody else.
 * {@see DeliverOwedAdministratorAlerts} sends them. The owner of the locked identity is told by
 * {@see NotifyLockedIdentities}; the administrators are the second audience, because an administrator's account is the
 * one whose takeover owns the back-office.
 *
 * **From the maintenance tick, never from the failing sign-in.** Reading somebody's memberships on the tenth attempt
 * against a resolved identity would be a timing oracle, and would say which addresses are administrators'. The failing
 * attempt only counts the lockout on the identity's own row, in the write the lock already takes
 * ({@see User::recordFailedAttempt()}), and does it alike for everybody; that count is what this sweep reads.
 *
 * **What is owed outlives the lock.** The obligation is the count, not the lock, so an unlock, a password reset, a
 * redeemed recovery secret or a password change that lifts the lock before the tick does not retire the alert.
 *
 * **One transaction per person, with their row held.** So the alerts and the mark that they are owed commit together,
 * and an erasure, which takes that row first, either deletes the alerts or runs before them. A lockout tripped inside
 * the wait after the last alert stays as it is, so the first tick after the wait reports it, with how many there were
 * and when the latest was. While an alert has reached nobody, further lockouts are added to it instead of owing
 * another. A lockout of anybody who administers nothing is discharged and starts no wait.
 *
 * **Served in a fresh random order each tick**, because a fault ends the tick: a failed flush closes Doctrine's unit of
 * work, as {@see NotifyLockedIdentities} records. In a fixed order one row that cannot be read would keep every lockout
 * behind it waiting for ever.
 */
final readonly class AlertAdministratorsOfLockouts
{
    public function __construct(
        private UnreportedLockoutDirectory $directory,
        private UserRepository $users,
        private FindMembershipStanding $memberships,
        private OwedAdministratorAlertRepository $alerts,
        private TransactionManager $transactions,
        private Clock $clock,
        private Randomizer $randomizer,
    ) {
    }

    public function oweAlerts(): void
    {
        $now = $this->clock->now();

        foreach ($this->randomizer->shuffleArray($this->directory->lockouts()) as $userId) {
            $this->transactions->transactional(fn () => $this->settle($userId, $now));
        }
    }

    private function settle(string $userId, DateTimeImmutable $now): void
    {
        $user = $this->users->findByIdForUpdate($userId);
        $lockouts = $user?->lockoutsOwedToAdministrators($now);

        if (!$user instanceof User || !$lockouts instanceof OwedLockouts) {
            return;
        }

        $administered = [];

        foreach ($this->memberships->allOf($userId) as $organizationId => $standing) {
            if ($standing->administers()) {
                $administered[] = $organizationId;
            }
        }

        if ([] === $administered) {
            $user->dischargeLockout($lockouts->latestOrdinal);
            $this->users->save($user);

            return;
        }

        foreach ($administered as $organizationId) {
            $this->owe($userId, $organizationId, $lockouts);
        }

        $user->markLockoutAlertOwed($lockouts->latestOrdinal, $now);
        $this->users->save($user);
    }

    private function owe(string $userId, string $organizationId, OwedLockouts $lockouts): void
    {
        $undelivered = $this->alerts->ofLockoutsForUpdate($userId, $organizationId);

        if (!$undelivered instanceof OwedAdministratorAlert) {
            $this->alerts->owe(OwedAdministratorAlert::oweOfLockouts($userId, $organizationId, $lockouts));

            return;
        }

        $undelivered->fold($lockouts);
        $this->alerts->save($undelivered);
    }
}

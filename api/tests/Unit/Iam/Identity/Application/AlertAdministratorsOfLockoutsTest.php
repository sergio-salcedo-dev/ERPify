<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use Erpify\Iam\Identity\Application\AlertAdministratorsOfLockouts;
use Erpify\Iam\Identity\Domain\Entity\OwedAdministratorAlert;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Enum\AdministratorAlertKind;
use Erpify\Organization\Membership\Application\FindMembershipStanding;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Organization\Membership\Application\InMemoryMembershipRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * The half of the lockout alert that decides who is owed one: every organization the locked person actively
 * administers, at the pace of its alerts, and nobody for anybody else — in one unit of work per person with their row
 * held.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the sweep's directory, repositories, unit of work and clock
 */
#[CoversClass(AlertAdministratorsOfLockouts::class)]
final class AlertAdministratorsOfLockoutsTest extends TestCase
{
    private const string NOW = '2041-03-07T10:15:20+00:00';

    private const int SEED = 20_261_202;

    private InMemoryMembershipRepository $memberships;

    private InMemoryOwedAdministratorAlertRepository $alerts;

    private InlineTransactionManager $transactions;

    protected function setUp(): void
    {
        parent::setUp();
        SystemClock::set(FixedClock::at(self::NOW));
        $this->memberships = new InMemoryMembershipRepository();
        $this->transactions = new InlineTransactionManager();
        $this->alerts = new InMemoryOwedAdministratorAlertRepository();
        $this->alerts->transactionWitness = $this->transactions;
    }

    #[Test]
    public function everyOrganizationThePersonAdministersIsOwedItsOwnAlertInsideTheUnitThatHoldsTheirRow(): void
    {
        $this->memberships->join(UserMother::DEFAULT_ID, FixedTenantContext::ORGANIZATION_ID, Role::ADMIN);
        $this->memberships->join(UserMother::DEFAULT_ID, FixedTenantContext::OTHER_ORGANIZATION_ID, Role::ADMIN);
        $users = new InMemoryUserRepository($this->lockedAt(self::NOW));

        $this->sweep($users, self::NOW);

        $this->assertSame(
            [
                [AdministratorAlertKind::SignInLock, FixedTenantContext::ORGANIZATION_ID],
                [AdministratorAlertKind::SignInLock, FixedTenantContext::OTHER_ORGANIZATION_ID],
            ],
            \array_map(
                static fn (OwedAdministratorAlert $alert): array => [$alert->kind(), $alert->organizationId()],
                $this->alerts->all(),
            ),
        );
        $this->assertSame([true, true], $this->alerts->owedInside);
        $this->assertSame([UserMother::DEFAULT_ID], $users->forUpdateCalls);
        $this->assertCount(1, $users->saved, 'the wait starts once, whatever the number of organizations');
    }

    /**
     * Only an administrator who may work there makes the lockout an organization's business: the one they are a plain
     * member of, or suspended in, hears nothing.
     */
    #[Test]
    public function anOrganizationThePersonDoesNotActivelyAdministerIsOwedNothing(): void
    {
        $this->memberships->join(UserMother::DEFAULT_ID, FixedTenantContext::ORGANIZATION_ID, Role::ADMIN);
        $this->memberships->join(UserMother::DEFAULT_ID, FixedTenantContext::OTHER_ORGANIZATION_ID, Role::ADMIN)
            ->suspend()
        ;

        $this->sweep(new InMemoryUserRepository($this->lockedAt(self::NOW)), self::NOW);

        $this->assertSame([FixedTenantContext::ORGANIZATION_ID], $this->organizationsOwed());
    }

    /**
     * It starts no wait: somebody made an administrator the same day is still alerted about at their next lockout.
     */
    #[Test]
    public function aLockoutOfSomebodyWhoAdministersNothingIsDischargedWithNoWaitStarted(): void
    {
        $user = $this->lockedAt(self::NOW);
        $membership = $this->memberships->join(
            UserMother::DEFAULT_ID,
            FixedTenantContext::ORGANIZATION_ID,
            Role::MANAGER,
        );
        $users = new InMemoryUserRepository($user);

        $this->sweep($users, self::NOW);

        $this->assertSame([], $this->alerts->all());
        $this->assertSame([$user], $users->saved, 'the discharge was not saved');
        $this->assertNull($user->lockoutsOwedToAdministrators(new DateTimeImmutable('2041-03-09T00:00:00+00:00')));

        $membership->changeRoles(Role::ADMIN);
        $this->lock($user, '2041-03-07T12:00:00+00:00');
        $this->sweep($users, '2041-03-07T12:05:00+00:00');

        $this->assertSame([FixedTenantContext::ORGANIZATION_ID], $this->organizationsOwed());
    }

    /**
     * A cheap lockout tripped on purpose holds back the next one for an hour and not for a day, and what the next alert
     * says is how many lockouts it held and when the latest was.
     */
    #[Test]
    public function aLockoutBehindADecoyIsOwedOnceTheWaitIsOverWithItsCountAndItsInstant(): void
    {
        $this->memberships->join(UserMother::DEFAULT_ID, FixedTenantContext::ORGANIZATION_ID, Role::ADMIN);
        $user = $this->lockedAt(self::NOW);
        $users = new InMemoryUserRepository($user);

        $this->sweep($users, self::NOW);
        $first = $this->alerts->all()[0] ?? $this->fail('the decoy owed nothing');
        $this->assertSame([1, self::NOW], $this->told($first));
        $this->alerts->remove($first);
        $this->lock($user, '2041-03-07T10:35:00+00:00');
        $this->lock($user, '2041-03-07T10:55:00+00:00');
        $this->sweep($users, '2041-03-07T11:15:20+00:00');

        $this->assertSame([], $this->alerts->all(), 'nothing more inside the wait');

        $this->sweep($users, '2041-03-07T11:20:00+00:00');
        $this->sweep($users, '2041-03-07T11:25:00+00:00');

        $this->assertSame(
            [[2, '2041-03-07T10:55:00+00:00']],
            \array_map($this->told(...), $this->alerts->all()),
        );
    }

    /**
     * An outage of days under an attack is one mail in each organization once it ends, for every lockout there was and
     * owed since the first, and not one mail for each wait that went by.
     */
    #[Test]
    public function whileAnAlertReachesNobodyTheNextLockoutsAreAddedToIt(): void
    {
        $this->memberships->join(UserMother::DEFAULT_ID, FixedTenantContext::ORGANIZATION_ID, Role::ADMIN);
        $this->memberships->join(UserMother::DEFAULT_ID, FixedTenantContext::OTHER_ORGANIZATION_ID, Role::ADMIN);
        $user = UserMother::create();
        $users = new InMemoryUserRepository($user);
        $start = new DateTimeImmutable(self::NOW);

        for ($hour = 0; $hour <= 24 * 4; ++$hour) {
            $at = $start->add(new DateInterval("PT{$hour}H"))->format(DateTimeInterface::ATOM);
            $user->clearLockout();
            $this->lock($user, $at);
            $this->sweep($users, $at);
        }

        $rows = $this->alerts->all();
        $this->assertSame(
            [FixedTenantContext::ORGANIZATION_ID, FixedTenantContext::OTHER_ORGANIZATION_ID],
            $this->organizationsOwed(),
        );
        $this->assertSame([self::NOW, self::NOW], \array_map(
            static fn (OwedAdministratorAlert $alert): string => $alert->createdAt()->format(DateTimeInterface::ATOM),
            $rows,
        ));
        // With one lockout an hour, hour 86 is the last at which a wait was over; the later ones are held for the next.
        $this->assertSame(\array_fill(0, 2, [87, '2041-03-11T00:15:20+00:00']), \array_map($this->told(...), $rows));
    }

    /**
     * An unlock, a password reset or a redeemed recovery secret may lift the lock before the tick: what is owed is the
     * lockout counted, not the lock.
     */
    #[Test]
    public function aLockoutLiftedBeforeTheTickIsStillOwed(): void
    {
        $this->memberships->join(UserMother::DEFAULT_ID, FixedTenantContext::ORGANIZATION_ID, Role::ADMIN);
        $user = $this->lockedAt(self::NOW);
        $user->clearLockout();

        $this->sweep(new InMemoryUserRepository($user), self::NOW);

        $this->assertCount(1, $this->alerts->all());
    }

    #[Test]
    public function aPersonErasedSinceTheyWereListedIsOwedNothing(): void
    {
        $this->memberships->join(UserMother::DEFAULT_ID, FixedTenantContext::ORGANIZATION_ID, Role::ADMIN);
        $users = new InMemoryUserRepository();

        $this->sweep($users, self::NOW);

        $this->assertSame([], $this->alerts->all());
        $this->assertSame([], $users->saved);
    }

    /**
     * The order is the generator's, not the directory's: a candidate that faults ends the tick, and in a fixed order it
     * would be first on every one.
     */
    #[Test]
    public function theCandidatesAreServedInTheOrderOfTheTick(): void
    {
        $ids = [
            '0190f500-0000-7000-8000-0000000000a1',
            '0190f500-0000-7000-8000-0000000000a2',
            '0190f500-0000-7000-8000-0000000000a3',
            '0190f500-0000-7000-8000-0000000000a4',
        ];
        $expected = $this->randomizer()->shuffleArray($ids);
        $this->assertNotSame($ids, $expected, 'the seed leaves the list as it was, so this proves nothing');
        $users = new InMemoryUserRepository();

        $this->sweep($users, self::NOW, $ids);

        $this->assertSame($expected, $users->forUpdateCalls);
    }

    /**
     * @param list<string> $lockedOut the ids the directory hands over
     */
    private function sweep(
        InMemoryUserRepository $users,
        string $at,
        array $lockedOut = [UserMother::DEFAULT_ID],
    ): void {
        // The subject reads the injected clock and the aggregates the ambient one: both stand at the tick.
        SystemClock::set(FixedClock::at($at));

        (new AlertAdministratorsOfLockouts(
            new FixedUnreportedLockoutDirectory($lockedOut),
            $users,
            new FindMembershipStanding($this->memberships),
            $this->alerts,
            $this->transactions,
            FixedClock::at($at),
            $this->randomizer(),
        ))->oweAlerts();
    }

    /**
     * @return array{int, string|null} how many lockouts the alert stands for and when it says the latest was
     */
    private function told(OwedAdministratorAlert $alert): array
    {
        return [$alert->occurrences(), $alert->lastOccurredAt()?->format(DateTimeInterface::ATOM)];
    }

    private function randomizer(): Randomizer
    {
        return new Randomizer(new Mt19937(self::SEED));
    }

    /**
     * @return list<string|null>
     */
    private function organizationsOwed(): array
    {
        return \array_map(
            static fn (OwedAdministratorAlert $alert): ?string => $alert->organizationId(),
            $this->alerts->all(),
        );
    }

    private function lockedAt(string $at): User
    {
        $user = UserMother::create();
        $this->lock($user, $at);

        return $user;
    }

    private function lock(User $user, string $at): void
    {
        for ($attempt = 0; $attempt < User::MAX_FAILED_ATTEMPTS; ++$attempt) {
            $user->recordFailedAttempt(new DateTimeImmutable($at));
        }

        $user->pullDomainEvents();
    }
}

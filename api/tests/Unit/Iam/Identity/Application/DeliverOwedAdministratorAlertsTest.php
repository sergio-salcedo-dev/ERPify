<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Closure;
use DateInterval;
use DateTimeImmutable;
use Erpify\Iam\Identity\Application\AlertedOrganizations;
use Erpify\Iam\Identity\Application\DeliverOwedAdministratorAlerts;
use Erpify\Iam\Identity\Application\RecordLockoutNoticeAuditBestEffort;
use Erpify\Iam\Identity\Application\SendAccountLockedEmailBestEffort;
use Erpify\Iam\Identity\Application\SendSecondStepNoticeEmailBestEffort;
use Erpify\Iam\Identity\Domain\Entity\OwedAdministratorAlert;
use Erpify\Iam\Identity\Domain\Enum\AdministratorAlertKind;
use Erpify\Iam\Identity\Domain\MailRecipient;
use Erpify\Iam\Identity\Domain\OwedLockouts;
use Erpify\Organization\Membership\Application\FindMembershipStanding;
use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Audit\Domain\AuditResource;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Double\Tenancy\RecordingOrganizationScope;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Organization\Membership\Application\InMemoryMembershipRepository;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;

/**
 * The alerts the other administrators are owed, delivered from the tick: every other active administrator is told
 * once per row, a delivery that reached someone discharges the row and is recorded under the kind's own action, one
 * that reached nobody is retried later and never dropped, a second-step lock is told only while its identity holds
 * `ADMIN`, a budget spent before any send leaves the rest owed, and a row whose delivery throws is put off without
 * holding up the others.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the sweep's rows, identities, address book, mail, audit and clock
 * @SuppressWarnings("PHPMD.TooManyMethods") those tests and what they build
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one test per outcome of a delivery
 * @SuppressWarnings("PHPMD.ExcessiveClassLength") every outcome of a delivery, over the same doubles
 */
#[CoversClass(DeliverOwedAdministratorAlerts::class)]
#[CoversClass(AlertedOrganizations::class)]
final class DeliverOwedAdministratorAlertsTest extends TestCase
{
    private const string NOW = '2041-03-07T10:15:20+00:00';

    private const string FIRST_ADMIN_ID = '0190f500-0000-7000-8000-0000000000b2';

    private const string FIRST_ADMIN = 'first-admin@erpify.test';

    private const string SECOND_ADMIN_ID = '0190f500-0000-7000-8000-0000000000b3';

    private const string SECOND_ADMIN = 'second-admin@erpify.test';

    private const string POISON_ID = '0190f500-0000-7000-8000-0000000000b4';

    private const string POISON_MESSAGE = 'the address book could not be read';

    private const string GONE_ID = '0190f500-0000-7000-8000-0000000000b5';

    private RecordingAuditLogger $audit;

    private InMemoryMembershipRepository $memberships;

    private RecordingOrganizationScope $scope;

    private RecordingSecondStepNoticeEmailSender $emails;

    private RecordingAccountLockedEmailSender $lockedEmails;

    protected function setUp(): void
    {
        parent::setUp();
        SystemClock::set(FixedClock::at(self::NOW));
        $this->audit = new RecordingAuditLogger();
        $this->scope = new RecordingOrganizationScope();
        $this->memberships = new InMemoryMembershipRepository();

        foreach ([UserMother::DEFAULT_ID, self::POISON_ID] as $userId) {
            $this->memberships->join($userId, FixedTenantContext::ORGANIZATION_ID, Role::ADMIN);
        }

        $this->emails = new RecordingSecondStepNoticeEmailSender();
        $this->lockedEmails = new RecordingAccountLockedEmailSender();
    }

    #[Test]
    public function anAdministratorsLockIsAlertedToEveryOtherAdministratorDischargedAndRecorded(): void
    {
        $alerts = $this->owed(AdministratorAlertKind::SecondStepLock);

        $this->deliver($alerts, Role::ADMIN);
        $this->deliver($alerts, Role::ADMIN);

        $this->assertSame(['alert ' . self::FIRST_ADMIN, 'alert ' . self::SECOND_ADMIN], $this->emails->sent);
        $this->assertSame(
            [self::FIRST_ADMIN_ID, self::SECOND_ADMIN_ID],
            \array_column($this->emails->recipients, 'userId'),
        );
        $this->assertSame([], $alerts->all(), 'the delivered alert was not discharged');
        $this->assertSame([FixedTenantContext::ORGANIZATION_ID], $this->scope->entered);
        $this->assertSame(['SECOND_FACTOR_LOCK_ADMINISTRATORS_ALERTED'], $this->actions());
        $this->assertSame([[]], \array_column($this->audit->records, 'metadata'), 'who was told is not recorded');
        $this->assertSame(
            [UserMother::DEFAULT_ID],
            \array_map(
                static fn (?AuditResource $resource): ?string => $resource?->id,
                \array_column($this->audit->records, 'resource'),
            ),
        );
    }

    /**
     * A reset was decided privileged by the act that owed it, and its mail is its own; the acting administrator is
     * among the recipients, because the address book excludes only the identity the alert is about.
     */
    #[Test]
    public function aFactorResetIsAlertedWithItsOwnMailAndRecordedUnderItsOwnAction(): void
    {
        $alerts = new InMemoryOwedAdministratorAlertRepository(OwedAdministratorAlert::owe(
            AdministratorAlertKind::FactorReset,
            UserMother::DEFAULT_ID,
            FixedTenantContext::ORGANIZATION_ID,
        ));

        $this->deliver($alerts, Role::VIEWER);

        $this->assertSame(
            ['reset-alert ' . self::FIRST_ADMIN, 'reset-alert ' . self::SECOND_ADMIN],
            $this->emails->sent,
        );
        $this->assertSame(['SECOND_FACTOR_RESET_ADMINISTRATORS_ALERTED'], $this->actions());
    }

    /**
     * Every lock owes a row, whatever the identity's roles; a lock of an identity that does not hold `ADMIN` when
     * the alert is delivered is told to nobody, and the row goes.
     */
    #[Test]
    public function aLockOfAnIdentityNotHoldingAdminIsDischargedUntold(): void
    {
        $alerts = $this->owed(AdministratorAlertKind::SecondStepLock);

        $this->deliver($alerts, Role::MANAGER);

        $this->assertSame([], $this->emails->sent);
        $this->assertSame([], $alerts->all());
        $this->assertSame([], $this->audit->records);
    }

    /**
     * A mailer outage never loses the alert: nothing reached anyone, so the row stays, counted and put off by the
     * doubled delay, and is delivered by the first tick after it.
     */
    #[Test]
    public function aDeliveryThatReachedNobodyIsRetriedLaterAndNeverDropped(): void
    {
        $alert = OwedAdministratorAlert::owe(AdministratorAlertKind::SecondStepLock, UserMother::DEFAULT_ID);
        $alerts = new InMemoryOwedAdministratorAlertRepository($alert);
        $this->emails->failFor = [self::FIRST_ADMIN, self::SECOND_ADMIN];

        $this->deliver($alerts, Role::ADMIN);

        $this->assertSame([$alert], $alerts->all());
        $this->assertSame(1, $alert->attempts());
        $this->assertSame($this->at('PT5M')->format('U'), $alert->nextAttemptAt()->format('U'));
        $this->assertSame([], $this->audit->records, 'an undelivered alert was recorded as delivered');

        $this->deliver($alerts, Role::ADMIN, FixedClock::at(self::NOW));
        $this->assertSame(1, $alert->attempts(), 'a row put off was tried before it was due');

        $this->emails->failFor = [self::FIRST_ADMIN];
        SystemClock::set(new FixedClock($this->at('PT5M')));
        $this->deliver($alerts, Role::ADMIN, new FixedClock($this->at('PT5M')));

        $this->assertSame(['alert ' . self::SECOND_ADMIN], $this->emails->sent, 'one administrator reached is enough');
        $this->assertSame([], $alerts->all());
        $this->assertSame(['SECOND_FACTOR_LOCK_ADMINISTRATORS_ALERTED'], $this->actions());
    }

    /**
     * With no other active administrator nobody can be told; the alert is discharged rather than kept for one
     * appointed later, as the sign-in alert is.
     */
    #[Test]
    public function withNoOtherAdministratorTheAlertIsDischargedUnrecorded(): void
    {
        $alerts = $this->owed(AdministratorAlertKind::FactorReset);

        $this->deliver($alerts, Role::ADMIN, administrators: [UserMother::DEFAULT_ID => UserMother::DEFAULT_EMAIL]);

        $this->assertSame([], $this->emails->sent);
        $this->assertSame([], $alerts->all());
        $this->assertSame([], $this->audit->records);
    }

    #[Test]
    public function anAlertAboutAnIdentityGoneIsDischargedUntold(): void
    {
        $alerts = $this->owed(AdministratorAlertKind::SecondStepLock);

        $this->sweep($alerts, new InMemoryUserRepository(), FixedClock::at(self::NOW))->deliver();

        $this->assertSame([], $this->emails->sent);
        $this->assertSame([], $alerts->all());
    }

    /**
     * Past its wall-clock budget the sweep makes no further send, and the first send it refuses ends the tick: the row
     * it did not reach is untouched — no send, no attempt counted — and due on the next tick, and so is a row behind it
     * that needed no mail at all.
     */
    #[Test]
    public function pastItsBudgetTheSweepLeavesTheRestOwedAndUntouched(): void
    {
        $alerts = new InMemoryOwedAdministratorAlertRepository(OwedAdministratorAlert::owe(
            AdministratorAlertKind::SecondStepLock,
            UserMother::DEFAULT_ID,
            FixedTenantContext::ORGANIZATION_ID,
        ));
        $later = OwedAdministratorAlert::owe(
            AdministratorAlertKind::FactorReset,
            UserMother::DEFAULT_ID,
            FixedTenantContext::ORGANIZATION_ID,
        );
        $alerts->owe($later);
        $aboutSomeoneGone = OwedAdministratorAlert::owe(
            AdministratorAlertKind::FactorReset,
            self::GONE_ID,
            FixedTenantContext::ORGANIZATION_ID,
        );
        $alerts->owe($aboutSomeoneGone);
        $clock = ManualClock::at(self::NOW);
        $this->emails->onAttempt = $this->spending($clock, 'PT8S');

        $this->deliver($alerts, Role::ADMIN, $clock);

        $this->assertSame([$later, $aboutSomeoneGone], $alerts->all(), 'only the first row was delivered');
        $this->assertSame(0, $later->attempts());
        $this->assertSame(['alert ' . self::FIRST_ADMIN, 'alert ' . self::SECOND_ADMIN], $this->emails->sent);
    }

    /**
     * The budget is read before every send, not only before every row: one that runs out between two recipients of
     * a row stops there, and the row is discharged and recorded because one administrator was reached.
     */
    #[Test]
    public function aBudgetSpentMidRowAfterReachingSomeoneDischargesTheRowAndStops(): void
    {
        $alerts = $this->owed(AdministratorAlertKind::SecondStepLock);
        $later = OwedAdministratorAlert::owe(AdministratorAlertKind::FactorReset, UserMother::DEFAULT_ID);
        $alerts->owe($later);
        $clock = ManualClock::at(self::NOW);
        $this->emails->onAttempt = $this->spending($clock, 'PT16S');

        $this->deliver($alerts, Role::ADMIN, $clock);

        $this->assertSame(['alert ' . self::FIRST_ADMIN], $this->emails->sent, 'the second recipient was past budget');
        $this->assertSame([$later], $alerts->all());
        $this->assertSame(0, $later->attempts());
        $this->assertSame(['SECOND_FACTOR_LOCK_ADMINISTRATORS_ALERTED'], $this->actions());
    }

    /**
     * A row whose budget ran out after sends that all failed reached nobody: it is counted and put off like any
     * delivery that reached nobody, never discharged and never recorded.
     */
    #[Test]
    public function aBudgetSpentMidRowWithNobodyReachedPutsTheRowOff(): void
    {
        $alert = OwedAdministratorAlert::owe(AdministratorAlertKind::SecondStepLock, UserMother::DEFAULT_ID);
        $alerts = new InMemoryOwedAdministratorAlertRepository($alert);
        $later = OwedAdministratorAlert::owe(AdministratorAlertKind::FactorReset, UserMother::DEFAULT_ID);
        $alerts->owe($later);
        $this->emails->failFor = [self::FIRST_ADMIN, self::SECOND_ADMIN];
        $attempted = [];
        $clock = ManualClock::at(self::NOW);
        $this->emails->onAttempt = static function (string $recipient) use ($clock, &$attempted): void {
            $attempted[] = $recipient;
            $clock->advance('PT16S');
        };

        $this->deliver($alerts, Role::ADMIN, $clock);

        $this->assertSame([self::FIRST_ADMIN], $attempted, 'the second recipient was past budget');
        $this->assertSame([$alert, $later], $alerts->all());
        $this->assertSame(1, $alert->attempts());
        $this->assertSame(0, $later->attempts(), 'the row behind it was never started');
        $this->assertSame([], $this->audit->records);
    }

    /**
     * A row whose delivery throws — a corrupt identity, an address book that fails on it — is reported on the
     * always-on channel by class name alone, put off like a delivery that reached nobody, and does not keep the rows
     * behind it from being delivered.
     */
    #[Test]
    public function aRowWhoseDeliveryThrowsIsPutOffReportedAndTheSweepGoesOn(): void
    {
        $poison = $this->poison();
        $alerts = new InMemoryOwedAdministratorAlertRepository($poison);
        $healthy = OwedAdministratorAlert::owe(AdministratorAlertKind::FactorReset, UserMother::DEFAULT_ID);
        $alerts->owe($healthy);
        $logger = new RecordingLogger();

        $this->sweepWithPoison($alerts, $logger)->deliver();

        $this->assertSame([$poison], $alerts->all(), 'the healthy row behind the poisoned one was not delivered');
        $this->assertSame(1, $poison->attempts());
        $this->assertSame(['SECOND_FACTOR_RESET_ADMINISTRATORS_ALERTED'], $this->actions());
        $this->assertCount(1, $logger->records);
        $this->assertSame(['exception_class' => RuntimeException::class], $logger->records[0]['context']);
        $this->assertStringNotContainsString(self::POISON_ID, $logger->records[0]['message']);
    }

    /**
     * When the row cannot even be put off, the unit of work is unusable — a failed flush closes it — and every later
     * write would fail too: the fault that poisoned the row leaves the tick, as any persistence fault does.
     */
    #[Test]
    public function aRowThatCannotBePutOffEndsTheTickWithItsOwnFault(): void
    {
        $poison = $this->poison();
        $alerts = new InMemoryOwedAdministratorAlertRepository($poison);
        $healthy = OwedAdministratorAlert::owe(
            AdministratorAlertKind::FactorReset,
            UserMother::DEFAULT_ID,
            FixedTenantContext::ORGANIZATION_ID,
        );
        $alerts->owe($healthy);
        $alerts->onSave = static function (): never {
            throw new LogicException('the entity manager is closed');
        };

        try {
            $this->sweepWithPoison($alerts, new RecordingLogger())->deliver();
            $this->fail('a row that could not be put off was absorbed');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame(self::POISON_MESSAGE, $runtimeException->getMessage());
        }

        $this->assertSame([], $this->emails->sent, 'the sweep went on past an unusable unit of work');
        $this->assertSame([$poison, $healthy], $alerts->all());
    }

    /**
     * Whose administrators to tell is read from the person's membership, and with none there is nobody to tell.
     */
    #[Test]
    public function anAlertAboutSomebodyWhoBelongsToNoOrganizationIsDischargedAndTellsNobody(): void
    {
        $this->memberships->deleteAllForUser(UserMother::DEFAULT_ID);
        $alerts = $this->owed(AdministratorAlertKind::SecondStepLock);

        $this->sweep($alerts, new InMemoryUserRepository(UserMother::create()), FixedClock::at(self::NOW))->deliver();

        $this->assertSame([], $this->emails->sent);
        $this->assertSame([], $this->scope->entered);
        $this->assertSame([], $alerts->all());
        $this->assertSame([], $this->actions());
    }

    #[Test]
    public function aSignInLockIsAlertedWithItsOwnMailAndRecordedUnderItsOwnAction(): void
    {
        $alerts = new InMemoryOwedAdministratorAlertRepository(OwedAdministratorAlert::oweOfLockouts(
            UserMother::DEFAULT_ID,
            FixedTenantContext::ORGANIZATION_ID,
            new OwedLockouts(7, 3, new DateTimeImmutable('2041-03-06T22:41:00+00:00')),
        ));

        $this->deliver($alerts, Role::ADMIN);

        $this->assertSame([self::FIRST_ADMIN, self::SECOND_ADMIN], $this->lockedEmails->alertedTo);
        $this->assertSame([3, '2041-03-06 22:41'], $this->lockedEmails->alertedLockouts[0] ?? null);
        $this->assertSame([], $this->emails->sent);
        $this->assertSame([], $alerts->all());
        $this->assertSame(['ACCOUNT_LOCKOUT_ADMINISTRATORS_ALERTED'], $this->actions());
    }

    /**
     * The mail told of three; the two folded in while it was in flight are owed still, and are the next mail.
     */
    #[Test]
    public function lockoutsFoldedInWhileTheMailIsInFlightAreNotDischargedUnsaid(): void
    {
        $alert = OwedAdministratorAlert::oweOfLockouts(
            UserMother::DEFAULT_ID,
            FixedTenantContext::ORGANIZATION_ID,
            new OwedLockouts(7, 3, new DateTimeImmutable('2041-03-06T22:41:00+00:00')),
        );
        $alerts = new InMemoryOwedAdministratorAlertRepository($alert);
        $folded = false;
        $this->lockedEmails = new RecordingAccountLockedEmailSender(
            sample: static function () use ($alert, &$folded): void {
                if (!$folded) {
                    $alert->fold(new OwedLockouts(9, 2, new DateTimeImmutable('2041-03-07T10:15:00+00:00')));
                    $folded = true;
                }
            },
        );

        $this->deliver($alerts, Role::ADMIN);
        $this->assertSame([$alert], $alerts->all(), 'the two folded in were discharged by a mail about the others');
        $this->deliver($alerts, Role::ADMIN);

        $this->assertSame([], $alerts->all());
        $this->assertSame([2, '2041-03-07 10:15'], \array_last($this->lockedEmails->alertedLockouts));
        $this->assertCount(4, $this->lockedEmails->alertedLockouts, 'two mails to each of the two');
    }

    /** An erasure while the mail is in flight took the row, and nothing puts it back. */
    #[Test]
    public function anAlertGoneWhileItsMailIsInFlightStaysGone(): void
    {
        $alerts = $this->owed(AdministratorAlertKind::SecondStepLock);
        $this->emails->onAttempt = static function () use ($alerts): void {
            $alerts->deleteAllForUser(UserMother::DEFAULT_ID);
        };

        $this->deliver($alerts, Role::ADMIN);

        $this->assertSame([], $alerts->all());
        $this->assertSame([], $alerts->removed);
    }

    /**
     * An alert that names no organization becomes one for each it concerns, and each is delivered inside its own. The
     * person administers two and is a plain member of a third, which hears nothing.
     */
    #[Test]
    public function anAlertThatNamesNoOrganizationIsGivenToEachThePersonAdministers(): void
    {
        $third = '0190f500-0000-7000-8000-0000000000d3';
        $this->memberships->join(UserMother::DEFAULT_ID, FixedTenantContext::OTHER_ORGANIZATION_ID, Role::ADMIN);
        $this->memberships->join(UserMother::DEFAULT_ID, $third, Role::MANAGER);
        $alerts = $this->owed(AdministratorAlertKind::SecondStepLock);

        $this->sweep($alerts, new InMemoryUserRepository(UserMother::create()), FixedClock::at(self::NOW))->deliver();

        $this->assertEqualsCanonicalizing(
            [FixedTenantContext::ORGANIZATION_ID, FixedTenantContext::OTHER_ORGANIZATION_ID],
            $this->scope->entered,
        );
        $this->assertSame([], $alerts->all());
        $this->assertCount(2, $this->actions());
    }

    /**
     * One organization owes three alerts and answers each send in eight seconds; another owes one, due after them all.
     * Whichever is served first, the other has its turn before the budget of the tick is spent.
     */
    #[Test]
    #[TestWith([1])]
    #[TestWith([2])]
    #[TestWith([3])]
    #[TestWith([4])]
    public function anOrganizationThatOwesManyAndSendsSlowlyLeavesAnotherItsTurn(int $seed): void
    {
        $alerts = new InMemoryOwedAdministratorAlertRepository();

        for ($owed = 0; $owed < 3; ++$owed) {
            $alerts->owe(OwedAdministratorAlert::owe(
                AdministratorAlertKind::FactorReset,
                UserMother::DEFAULT_ID,
                FixedTenantContext::ORGANIZATION_ID,
            ));
        }

        $this->memberships->join(self::POISON_ID, FixedTenantContext::OTHER_ORGANIZATION_ID, Role::ADMIN);
        SystemClock::set(new FixedClock($this->at('PT1M')));
        $alerts->owe(OwedAdministratorAlert::owe(
            AdministratorAlertKind::FactorReset,
            self::POISON_ID,
            FixedTenantContext::OTHER_ORGANIZATION_ID,
        ));
        $users = new InMemoryUserRepository(UserMother::create());
        $users->seeded[] = UserMother::create(self::POISON_ID, 'elsewhere@erpify.test');
        $clock = new ManualClock($this->at('PT1M'));
        $this->emails->onAttempt = $this->spending($clock, 'PT8S');

        $this->sweep($alerts, $users, $clock, seed: $seed)->deliver();

        $this->assertEqualsCanonicalizing(
            [FixedTenantContext::ORGANIZATION_ID, FixedTenantContext::OTHER_ORGANIZATION_ID],
            $this->scope->entered,
        );
        $this->assertCount(2, $alerts->all(), 'each organization had one alert delivered');
    }

    /**
     * One mailbox answers no send and takes longer than a turn to say so, and another organization always waits. Tried
     * first on every tick it would be the only one ever tried.
     */
    #[Test]
    #[TestWith([1])]
    #[TestWith([2])]
    #[TestWith([3])]
    #[TestWith([4])]
    public function aMailboxThatSpendsTheTurnDoesNotKeepTheOthersFromHearing(int $seed): void
    {
        $watched = OwedAdministratorAlert::owe(
            AdministratorAlertKind::FactorReset,
            UserMother::DEFAULT_ID,
            FixedTenantContext::ORGANIZATION_ID,
        );
        $alerts = new InMemoryOwedAdministratorAlertRepository($watched);
        $this->memberships->join(self::POISON_ID, FixedTenantContext::OTHER_ORGANIZATION_ID, Role::ADMIN);
        $this->memberships->deleteAllForUser(UserMother::DEFAULT_ID);
        $this->memberships->join(UserMother::DEFAULT_ID, FixedTenantContext::ORGANIZATION_ID, Role::ADMIN);
        $users = new InMemoryUserRepository(UserMother::create());
        $users->seeded[] = UserMother::create(self::POISON_ID, 'elsewhere@erpify.test');
        $clock = ManualClock::at(self::NOW);
        $this->emails->failFor = [self::FIRST_ADMIN];
        $this->emails->onAttempt = static function (string $recipient) use ($clock): void {
            if (self::FIRST_ADMIN === $recipient) {
                $clock->advance('PT6S');
            }
        };
        $sweep = $this->sweep($alerts, $users, $clock, seed: $seed);

        for ($tick = 0; $tick < 10 && \in_array($watched, $alerts->all(), true); ++$tick) {
            for ($owed = 0; $owed < 3; ++$owed) {
                $alerts->owe(OwedAdministratorAlert::owe(
                    AdministratorAlertKind::FactorReset,
                    self::POISON_ID,
                    FixedTenantContext::OTHER_ORGANIZATION_ID,
                ));
            }

            $sweep->deliver();
            $clock->advance('P1D');
        }

        $this->assertNotContains($watched, $alerts->all(), 'nobody of the first organization ever heard');
    }

    /** Naming the organizations of one alert is a write of its own, and its failure is not the others'. */
    #[Test]
    public function anAlertThatCannotBeGivenItsOrganizationsDoesNotKeepTheNamedOnesFromBeingDelivered(): void
    {
        $alerts = $this->owed(AdministratorAlertKind::SecondStepLock);
        $named = OwedAdministratorAlert::owe(
            AdministratorAlertKind::FactorReset,
            UserMother::DEFAULT_ID,
            FixedTenantContext::ORGANIZATION_ID,
        );
        $alerts->owe($named);
        $alerts->onSave = static function (): never {
            throw new LogicException('the entity manager is closed');
        };

        try {
            $this->deliver($alerts, Role::ADMIN);
            $this->fail('a write that cannot be made was absorbed');
        } catch (LogicException) {
            $this->assertNotContains($named, $alerts->all());
        }

        $this->assertSame(['SECOND_FACTOR_RESET_ADMINISTRATORS_ALERTED'], $this->actions());
    }

    /** Alone, an organization has the whole budget: its turn ends for somebody else's sake. */
    #[Test]
    public function withNobodyWaitingATurnIsTheWholeBudget(): void
    {
        $alerts = $this->owed(AdministratorAlertKind::SecondStepLock);
        $clock = ManualClock::at(self::NOW);
        $this->emails->onAttempt = $this->spending($clock, 'PT8S');

        $this->deliver($alerts, Role::ADMIN, $clock);

        $this->assertCount(2, $this->emails->sent);
    }

    /**
     * The budget that ends after the first organization leaves the second its own row, named and untouched.
     */
    #[Test]
    public function aBudgetSpentBetweenTwoOrganizationsLeavesTheSecondItsOwnAlert(): void
    {
        $this->memberships->join(UserMother::DEFAULT_ID, FixedTenantContext::OTHER_ORGANIZATION_ID, Role::ADMIN);
        $alerts = $this->owed(AdministratorAlertKind::SecondStepLock);
        $clock = ManualClock::at(self::NOW);
        $this->emails->onAttempt = $this->spending($clock, 'PT16S');

        $this->sweep($alerts, new InMemoryUserRepository(UserMother::create()), $clock)->deliver();

        $told = $this->scope->entered[0] ?? null;
        $left = \array_values(\array_diff(
            [FixedTenantContext::ORGANIZATION_ID, FixedTenantContext::OTHER_ORGANIZATION_ID],
            [$told],
        ));
        $this->assertSame(
            [[$left[0] ?? null, 0]],
            \array_map(
                static fn (OwedAdministratorAlert $alert): array => [$alert->organizationId(), $alert->attempts()],
                $alerts->all(),
            ),
        );
        $this->assertCount(1, $this->emails->sent);
    }

    /**
     * Its administrators may hear of somebody only while the person is theirs.
     */
    #[Test]
    public function anAlertOfAnOrganizationThePersonLeftIsDischargedUntold(): void
    {
        $alerts = new InMemoryOwedAdministratorAlertRepository(OwedAdministratorAlert::owe(
            AdministratorAlertKind::SignInLock,
            UserMother::DEFAULT_ID,
            FixedTenantContext::OTHER_ORGANIZATION_ID,
        ));

        $this->deliver($alerts, Role::ADMIN);

        $this->assertSame([], $this->lockedEmails->alertedTo);
        $this->assertSame([], $this->scope->entered);
        $this->assertSame([], $alerts->all());
    }

    /**
     * With one organization left the row would be that one's, and tell it what the other was told.
     */
    #[Test]
    public function whoLeavesWhileTheirMailIsInFlightIsWrittenAboutToNobody(): void
    {
        $alerts = $this->owed(AdministratorAlertKind::FactorReset);
        $this->emails->onAttempt = function (): void {
            $this->memberships->deleteAllForUser(UserMother::DEFAULT_ID);
            $this->memberships->join(
                UserMother::DEFAULT_ID,
                FixedTenantContext::OTHER_ORGANIZATION_ID,
                Role::VIEWER,
            );
        };

        $this->deliver($alerts, Role::ADMIN);

        $this->assertCount(2, $this->emails->sent);
        $this->assertSame([], $alerts->all());
        $this->assertSame([], $this->actions());
    }

    private function poison(): OwedAdministratorAlert
    {
        return OwedAdministratorAlert::owe(
            AdministratorAlertKind::FactorReset,
            self::POISON_ID,
            FixedTenantContext::ORGANIZATION_ID,
        );
    }

    private function sweepWithPoison(
        InMemoryOwedAdministratorAlertRepository $alerts,
        RecordingLogger $logger,
    ): DeliverOwedAdministratorAlerts {
        $users = new InMemoryUserRepository(UserMother::create());
        $users->seeded[] = UserMother::create(self::POISON_ID, 'poisoned@erpify.test');

        return new DeliverOwedAdministratorAlerts(
            $alerts,
            new AlertedOrganizations($users, new FindMembershipStanding($this->memberships)),
            new PoisonedAdministratorAddressBook(
                self::POISON_ID,
                self::POISON_MESSAGE,
                [
                    new MailRecipient(self::FIRST_ADMIN_ID, self::FIRST_ADMIN),
                    new MailRecipient(self::SECOND_ADMIN_ID, self::SECOND_ADMIN),
                ],
            ),
            $this->scope,
            new InlineTransactionManager(),
            new SendAccountLockedEmailBestEffort($this->lockedEmails, new NullLogger()),
            new SendSecondStepNoticeEmailBestEffort($this->emails, new NullLogger()),
            new RecordLockoutNoticeAuditBestEffort(
                new InMemoryIdentityRowLock($users),
                IdentityAudits::to($this->audit, $this->memberships),
                new NullLogger(),
            ),
            FixedClock::at(self::NOW),
            $logger,
            new Randomizer(new Mt19937(1)),
        );
    }

    /** @return Closure(): void advancing `$clock` by `$interval` on each send attempt */
    private function spending(ManualClock $clock, string $interval): Closure
    {
        return static function () use ($clock, $interval): void {
            $clock->advance($interval);
        };
    }

    private function owed(AdministratorAlertKind $kind): InMemoryOwedAdministratorAlertRepository
    {
        return new InMemoryOwedAdministratorAlertRepository(OwedAdministratorAlert::owe($kind, UserMother::DEFAULT_ID));
    }

    /**
     * @param array<string, string>|null $administrators id => address; the subject and two others by default
     */
    private function deliver(
        InMemoryOwedAdministratorAlertRepository $alerts,
        Role $subjectRole,
        ?Clock $clock = null,
        ?array $administrators = null,
    ): void {
        $this->memberships->deleteAllForUser(UserMother::DEFAULT_ID);
        $this->memberships->join(UserMother::DEFAULT_ID, FixedTenantContext::ORGANIZATION_ID, $subjectRole);
        $this->sweep(
            $alerts,
            new InMemoryUserRepository(UserMother::create()),
            $clock ?? FixedClock::at(self::NOW),
            $administrators,
        )->deliver();
    }

    /**
     * @param array<string, string>|null $administrators
     */
    private function sweep(
        InMemoryOwedAdministratorAlertRepository $alerts,
        InMemoryUserRepository $users,
        Clock $clock,
        ?array $administrators = null,
        int $seed = 1,
    ): DeliverOwedAdministratorAlerts {
        return new DeliverOwedAdministratorAlerts(
            $alerts,
            new AlertedOrganizations($users, new FindMembershipStanding($this->memberships)),
            new FixedSecondStepNoticeDirectory([], $administrators ?? [
                UserMother::DEFAULT_ID => UserMother::DEFAULT_EMAIL,
                self::FIRST_ADMIN_ID => self::FIRST_ADMIN,
                self::SECOND_ADMIN_ID => self::SECOND_ADMIN,
            ]),
            $this->scope,
            new InlineTransactionManager(),
            new SendAccountLockedEmailBestEffort($this->lockedEmails, new NullLogger()),
            new SendSecondStepNoticeEmailBestEffort($this->emails, new NullLogger()),
            new RecordLockoutNoticeAuditBestEffort(
                new InMemoryIdentityRowLock($users),
                IdentityAudits::to($this->audit, $this->memberships),
                new NullLogger(),
            ),
            $clock,
            new NullLogger(),
            new Randomizer(new Mt19937($seed)),
        );
    }

    /** @return list<mixed> */
    private function actions(): array
    {
        return \array_column($this->audit->records, 'action');
    }

    private function at(string $after): DateTimeImmutable
    {
        return (new DateTimeImmutable(self::NOW))->add(new DateInterval($after));
    }
}

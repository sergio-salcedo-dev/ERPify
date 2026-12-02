<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use DateInterval;
use DateTimeImmutable;
use Erpify\Iam\Identity\Application\DeliverOwedAdministratorAlerts;
use Erpify\Iam\Identity\Application\RecordLockoutNoticeAuditBestEffort;
use Erpify\Iam\Identity\Application\SendSecondStepNoticeEmailBestEffort;
use Erpify\Iam\Identity\Domain\Entity\OwedAdministratorAlert;
use Erpify\Iam\Identity\Domain\Enum\AdministratorAlertKind;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Audit\Domain\AuditResource;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The alerts the other administrators are owed, delivered from the tick: every other active administrator is told
 * once per row, a delivery that reached someone discharges the row and is recorded under the kind's own action, one
 * that reached nobody is retried later and never dropped, a second-step lock is told only while its identity holds
 * `ADMIN`, and a spent budget leaves the rest owed.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the sweep's rows, identities, address book, mail, audit and clock
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one test per outcome of a delivery
 */
#[CoversClass(DeliverOwedAdministratorAlerts::class)]
final class DeliverOwedAdministratorAlertsTest extends TestCase
{
    private const string NOW = '2041-03-07T10:15:20+00:00';

    private const string FIRST_ADMIN_ID = '0190f500-0000-7000-8000-0000000000b2';

    private const string FIRST_ADMIN = 'first-admin@erpify.test';

    private const string SECOND_ADMIN_ID = '0190f500-0000-7000-8000-0000000000b3';

    private const string SECOND_ADMIN = 'second-admin@erpify.test';

    private RecordingAuditLogger $audit;

    private RecordingSecondStepNoticeEmailSender $emails;

    protected function setUp(): void
    {
        parent::setUp();
        SystemClock::set(FixedClock::at(self::NOW));
        $this->audit = new RecordingAuditLogger();
        $this->emails = new RecordingSecondStepNoticeEmailSender();
    }

    #[Test]
    public function anAdministratorsLockIsAlertedToEveryOtherAdministratorDischargedAndRecorded(): void
    {
        $alerts = $this->owed(AdministratorAlertKind::SecondStepLock);

        $this->deliver($alerts, Role::ADMIN);
        $this->deliver($alerts, Role::ADMIN);

        $this->assertSame(['alert ' . self::FIRST_ADMIN, 'alert ' . self::SECOND_ADMIN], $this->emails->sent);
        $this->assertSame([], $alerts->all(), 'the delivered alert was not discharged');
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
        $alerts = $this->owed(AdministratorAlertKind::FactorReset);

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
     * Past its wall-clock budget the sweep starts on no further row: the one it did not reach is untouched — no send,
     * no attempt counted — and due on the next tick.
     */
    #[Test]
    public function pastItsBudgetTheSweepLeavesTheRestOwedAndUntouched(): void
    {
        $alerts = $this->owed(AdministratorAlertKind::SecondStepLock);
        $later = OwedAdministratorAlert::owe(AdministratorAlertKind::FactorReset, UserMother::DEFAULT_ID);
        $alerts->owe($later);
        $clock = ManualClock::at(self::NOW);
        $this->emails->onSend = static function () use ($clock): void {
            $clock->advance('PT31S');
        };

        $this->deliver($alerts, Role::ADMIN, $clock);

        $this->assertSame([$later], $alerts->all(), 'only the first row was delivered');
        $this->assertSame(0, $later->attempts());
        $this->assertSame(['alert ' . self::FIRST_ADMIN, 'alert ' . self::SECOND_ADMIN], $this->emails->sent);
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
        $this->sweep(
            $alerts,
            new InMemoryUserRepository(UserMother::create(roles: [$subjectRole])),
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
    ): DeliverOwedAdministratorAlerts {
        return new DeliverOwedAdministratorAlerts(
            $alerts,
            $users,
            new FixedSecondStepNoticeDirectory([], $administrators ?? [
                UserMother::DEFAULT_ID => UserMother::DEFAULT_EMAIL,
                self::FIRST_ADMIN_ID => self::FIRST_ADMIN,
                self::SECOND_ADMIN_ID => self::SECOND_ADMIN,
            ]),
            new SendSecondStepNoticeEmailBestEffort($this->emails, new NullLogger()),
            new RecordLockoutNoticeAuditBestEffort(new InMemoryIdentityRowLock($users), $this->audit, new NullLogger()),
            $clock,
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

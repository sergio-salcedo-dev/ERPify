<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use DateTimeImmutable;
use Erpify\Iam\Identity\Application\LockedFactorConfirmation;
use Erpify\Iam\Identity\Application\ResetSecondFactor;
use Erpify\Iam\Identity\Application\SendSecondStepNoticeEmailBestEffort;
use Erpify\Iam\Identity\Domain\Entity\OwedAdministratorAlert;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Domain\Enum\AdministratorAlertKind;
use Erpify\Iam\Identity\Domain\Exception\LockedFactorResetUnconfirmed;
use Erpify\Iam\Session\Application\RevokeAllSessions;
use Erpify\Organization\Membership\Application\FindMembershipStanding;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Audit\Domain\ActorContext;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\TotpFactorMother;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Iam\Session\Application\InMemorySessionRepository;
use Erpify\Tests\Unit\Iam\Session\Application\RecordingSessionSubjectLock;
use Erpify\Tests\Unit\Organization\Membership\Application\InMemoryMembershipRepository;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\FixedActorContextFactory;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use Erpify\Tests\Unit\Shared\Crypto\InMemoryKeystore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * What the reset of an administrator's factor owes the other active administrators: an alert of the reset, written in
 * the reset's own transaction so it commits with the act and outlives any fault after it — and nothing after the
 * commit that a failing mailer or address book could lose. A lock the deleted row had not told is not the reset's to
 * owe: the refusal that locked owed it already.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the real session revocation and the doubles of every port
 */
#[CoversClass(ResetSecondFactor::class)]
final class ResetSecondFactorAdministratorAlertTest extends TestCase
{
    private const string NOW = '2041-03-07T10:15:20+00:00';

    private const string ACTOR_ID = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a66';

    private RecordingSecondStepNoticeEmailSender $emails;

    private InMemoryOwedAdministratorAlertRepository $alerts;

    private InlineTransactionManager $transactions;

    private InMemoryMembershipRepository $memberships;

    protected function setUp(): void
    {
        parent::setUp();
        SystemClock::set(FixedClock::at(self::NOW));
        $this->emails = new RecordingSecondStepNoticeEmailSender();
        $this->transactions = new InlineTransactionManager();
        $this->memberships = new InMemoryMembershipRepository();
        $this->alerts = new InMemoryOwedAdministratorAlertRepository();
        $this->alerts->transactionWitness = $this->transactions;
    }

    /**
     * The alert is owed inside the unit of work, and nothing is mailed to an administrator from the request: the tick
     * delivers it, to every other active administrator, the acting one included.
     */
    #[Test]
    public function anAdministratorsResetOwesTheAlertInsideItsUnitAndMailsNoAdministrator(): void
    {
        $this->reset(TotpFactorMother::enabledFor(), Role::ADMIN);

        $this->assertSame(
            [AdministratorAlertKind::FactorReset],
            $this->alerts->kindsOwedAbout(UserMother::DEFAULT_ID),
        );
        $this->assertSame([true], $this->alerts->owedInside);
        $this->assertSame(['reset ' . UserMother::DEFAULT_EMAIL], $this->emails->sent);
    }

    /**
     * A confirmed reset of a locked factor whose lock was never told owes only its own alert: the lock's was owed by
     * the refusal that locked it, in a row the deleted factor never held.
     */
    #[Test]
    public function aResetOfAnUntoldLockOwesOnlyItsOwnAlert(): void
    {
        $this->reset($this->lockedFactor(), Role::ADMIN);

        $this->assertSame(
            [AdministratorAlertKind::FactorReset],
            $this->alerts->kindsOwedAbout(UserMother::DEFAULT_ID),
        );
    }

    /**
     * Each organization the person administers is owed its own, and a suspension there does not hide it: the role is
     * still theirs.
     */
    #[Test]
    public function everyOrganizationThePersonAdministersIsOwedItsOwnAlert(): void
    {
        $this->memberships->join(UserMother::DEFAULT_ID, FixedTenantContext::OTHER_ORGANIZATION_ID, Role::ADMIN)
            ->suspend()
        ;

        $this->reset(TotpFactorMother::enabledFor(), Role::ADMIN);

        $this->assertSame(
            [FixedTenantContext::ORGANIZATION_ID, FixedTenantContext::OTHER_ORGANIZATION_ID],
            \array_map(
                static fn (OwedAdministratorAlert $alert): ?string => $alert->organizationId(),
                $this->alerts->all(),
            ),
        );
    }

    #[Test]
    public function aMembersResetOwesNoAlert(): void
    {
        $this->reset($this->lockedFactor(), Role::MANAGER);

        $this->assertSame([], $this->alerts->all());
        $this->assertSame(['reset ' . UserMother::DEFAULT_EMAIL], $this->emails->sent);
    }

    /**
     * A reset refused inside its unit owes nothing: the obligation is decided after every refusal of the act.
     */
    #[Test]
    public function aRefusedResetOwesNothing(): void
    {
        $this->memberships->join(UserMother::DEFAULT_ID, FixedTenantContext::ORGANIZATION_ID, Role::ADMIN);
        $factors = new InMemoryTotpFactorRepository($this->lockedFactor());

        try {
            $this->useCase($factors)->run(UserMother::DEFAULT_ID);
            $this->fail('an unconfirmed reset of a locked factor went through');
        } catch (LockedFactorResetUnconfirmed) {
            $this->assertSame([], $this->alerts->all());
        }
    }

    private function reset(TotpFactor $factor, Role $role): void
    {
        $this->memberships->join(UserMother::DEFAULT_ID, FixedTenantContext::ORGANIZATION_ID, $role);
        $this->useCase(new InMemoryTotpFactorRepository($factor))
            ->run(UserMother::DEFAULT_ID, LockedFactorConfirmation::Given)
        ;
    }

    private function useCase(InMemoryTotpFactorRepository $factors): ResetSecondFactor
    {
        return new ResetSecondFactor(
            new InMemoryUserRepository(UserMother::create()),
            $factors,
            new InMemoryKeystore(),
            new RevokeAllSessions(
                new InMemorySessionRepository(),
                new RecordingEventBus(),
                new InlineTransactionManager(),
                new FixedClock(SystemClock::now()),
                new RecordingSessionSubjectLock(),
            ),
            IdentityAudits::to(new RecordingAuditLogger()),
            new FixedActorContextFactory(ActorContext::forUser(self::ACTOR_ID)),
            $this->alerts,
            new SendSecondStepNoticeEmailBestEffort($this->emails, new NullLogger()),
            AccountActs::onAPersonOfNoOtherOrganization(),
            new FindMembershipStanding($this->memberships),
            $this->transactions,
        );
    }

    private function lockedFactor(): TotpFactor
    {
        $factor = TotpFactorMother::enabledFor();

        for ($refusal = 0; $refusal < TotpFactor::MAX_FAILED_CODES; ++$refusal) {
            $factor->recordRefusedCode(new DateTimeImmutable(self::NOW));
        }

        return $factor;
    }
}

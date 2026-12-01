<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use DateTimeImmutable;
use Erpify\Iam\Identity\Application\AlertOtherAdministratorsBestEffort;
use Erpify\Iam\Identity\Application\LockedFactorConfirmation;
use Erpify\Iam\Identity\Application\ResetSecondFactor;
use Erpify\Iam\Identity\Application\SendSecondStepNoticeEmailBestEffort;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Domain\Repository\AdministratorAddressBook;
use Erpify\Iam\Session\Application\RevokeAllSessions;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Audit\Domain\ActorContext;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\TotpFactorMother;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Iam\Session\Application\InMemorySessionRepository;
use Erpify\Tests\Unit\Iam\Session\Application\RecordingSessionSubjectLock;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\FixedActorContextFactory;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use Erpify\Tests\Unit\Shared\Crypto\InMemoryKeystore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * What the reset of an administrator's factor tells the other active administrators after its commit: the reset, the
 * acting one included; a second-step lock nobody had been told about, which the deleted row can no longer owe them;
 * and nothing that could fail the committed reset when the address book cannot be read.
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

    private const string ACTOR_EMAIL = 'boss@erpify.test';

    private const string OTHER_ADMIN_ID = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a67';

    private const string OTHER_ADMIN_EMAIL = 'carol@erpify.test';

    private RecordingSecondStepNoticeEmailSender $emails;

    protected function setUp(): void
    {
        parent::setUp();
        SystemClock::set(FixedClock::at(self::NOW));
        $this->emails = new RecordingSecondStepNoticeEmailSender();
    }

    /**
     * For an administrator account every other active administrator is alerted, and the acting one is among them: a
     * caller whose session was stolen is the one best placed to notice an act they did not make.
     */
    #[Test]
    public function anAdministratorsResetAlertsEveryOtherActiveAdministratorTheActingOneIncluded(): void
    {
        $this->reset(TotpFactorMother::enabledFor(), Role::ADMIN);

        $this->assertSame(
            [
                'reset ' . UserMother::DEFAULT_EMAIL,
                'reset-alert ' . self::ACTOR_EMAIL,
                'reset-alert ' . self::OTHER_ADMIN_EMAIL,
            ],
            $this->emails->sent,
        );
    }

    /**
     * A confirmed reset of a locked factor whose lock was never told: the tick will never send that alert now, so the
     * reset does, after its own.
     */
    #[Test]
    public function aResetOfAnUntoldLockAlsoAlertsTheLock(): void
    {
        $this->reset($this->lockedFactor(), Role::ADMIN);

        $this->assertSame(
            [
                'reset ' . UserMother::DEFAULT_EMAIL,
                'reset-alert ' . self::ACTOR_EMAIL,
                'reset-alert ' . self::OTHER_ADMIN_EMAIL,
                'alert ' . self::ACTOR_EMAIL,
                'alert ' . self::OTHER_ADMIN_EMAIL,
            ],
            $this->emails->sent,
        );
    }

    #[Test]
    public function aMembersResetOfAnUntoldLockAlertsNobody(): void
    {
        $this->reset($this->lockedFactor(), Role::MANAGER);

        $this->assertSame(['reset ' . UserMother::DEFAULT_EMAIL], $this->emails->sent);
    }

    /**
     * The reset has committed when the alerts are read: an address book that cannot be read is reported, never
     * thrown, so the act does not answer 500 after it happened.
     */
    #[Test]
    public function anUnreadableAddressBookNeverFailsTheCommittedReset(): void
    {
        $factors = new InMemoryTotpFactorRepository($this->lockedFactor());

        $this->useCase($factors, Role::ADMIN, new UnreadableAdministratorAddressBook())
            ->run(UserMother::DEFAULT_ID, LockedFactorConfirmation::Given)
        ;

        $this->assertFalse($factors->hasEnabledFactor(UserMother::DEFAULT_ID));
        $this->assertSame(['reset ' . UserMother::DEFAULT_EMAIL], $this->emails->sent);
    }

    private function reset(TotpFactor $factor, Role $role): void
    {
        $this->useCase(new InMemoryTotpFactorRepository($factor), $role)
            ->run(UserMother::DEFAULT_ID, LockedFactorConfirmation::Given)
        ;
    }

    private function useCase(
        InMemoryTotpFactorRepository $factors,
        Role $role,
        ?AdministratorAddressBook $addresses = null,
    ): ResetSecondFactor {
        $notices = new SendSecondStepNoticeEmailBestEffort($this->emails, new NullLogger());

        return new ResetSecondFactor(
            new InMemoryUserRepository(UserMother::create(roles: [$role])),
            $factors,
            new InMemoryKeystore(),
            new RevokeAllSessions(
                new InMemorySessionRepository(),
                new RecordingEventBus(),
                new InlineTransactionManager(),
                new FixedClock(SystemClock::now()),
                new RecordingSessionSubjectLock(),
            ),
            new RecordingAuditLogger(),
            new FixedActorContextFactory(ActorContext::forUser(self::ACTOR_ID)),
            new AlertOtherAdministratorsBestEffort(
                $addresses ?? new FixedSecondStepNoticeDirectory(administrators: [
                    self::ACTOR_ID => self::ACTOR_EMAIL,
                    UserMother::DEFAULT_ID => UserMother::DEFAULT_EMAIL,
                    self::OTHER_ADMIN_ID => self::OTHER_ADMIN_EMAIL,
                ]),
                $notices,
                new NullLogger(),
            ),
            $notices,
            new InlineTransactionManager(),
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

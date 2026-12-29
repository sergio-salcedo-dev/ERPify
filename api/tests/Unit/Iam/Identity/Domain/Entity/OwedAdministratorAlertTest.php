<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Domain\Entity;

use DateInterval;
use DateTimeImmutable;
use Erpify\Iam\Identity\Domain\Entity\OwedAdministratorAlert;
use Erpify\Iam\Identity\Domain\Enum\AdministratorAlertKind;
use Erpify\Iam\Identity\Domain\OwedLockouts;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An owed alert is due the moment it is owed, carries an identity of its own, and a delivery that reached nobody puts
 * it off by a delay that doubles up to a ceiling — never drops it.
 *
 * @internal
 */
#[CoversClass(OwedAdministratorAlert::class)]
final class OwedAdministratorAlertTest extends TestCase
{
    private const string NOW = '2041-03-07T10:15:20+00:00';

    private const string USER_ID = '0190F500-0000-7000-8000-0000000000A1';

    protected function setUp(): void
    {
        parent::setUp();
        SystemClock::set(FixedClock::at(self::NOW));
    }

    #[Test]
    public function anAlertIsDueTheMomentItIsOwedAndEachOneIsItsOwn(): void
    {
        $first = OwedAdministratorAlert::owe(AdministratorAlertKind::SecondStepLock, self::USER_ID);
        $second = OwedAdministratorAlert::owe(AdministratorAlertKind::SecondStepLock, self::USER_ID);

        $this->assertSame(\strtolower(self::USER_ID), $first->userId());
        $this->assertSame(AdministratorAlertKind::SecondStepLock, $first->kind());
        $this->assertSame(0, $first->attempts());
        $this->assertSame((new DateTimeImmutable(self::NOW))->format('U'), $first->createdAt()->format('U'));
        $this->assertSame($first->createdAt(), $first->nextAttemptAt(), 'due the moment it is owed');
        $this->assertNotSame($first->getId(), $second->getId(), 'two acts in one instant are two alerts');
    }

    #[Test]
    public function aFailedDeliveryPutsTheAlertOffByADoublingDelayUpToItsCeiling(): void
    {
        $alert = OwedAdministratorAlert::owe(AdministratorAlertKind::FactorReset, self::USER_ID);
        $now = new DateTimeImmutable(self::NOW);
        $delays = [];

        for ($attempt = 1; $attempt <= 9; ++$attempt) {
            $alert->recordFailedDelivery($now);
            $delays[] = ($alert->nextAttemptAt()->getTimestamp() - $now->getTimestamp()) / 60;
        }

        $this->assertSame([5, 10, 20, 40, 80, 160, 320, 360, 360], $delays);
        $this->assertSame(9, $alert->attempts());
        $this->assertSame($now->add(new DateInterval('PT6H'))->format('U'), $alert->nextAttemptAt()->format('U'));
    }

    /**
     * Lockouts added to an alert nobody has read make it one alert of more, owed since the first of them.
     */
    #[Test]
    public function lockoutsFoldedIntoAnUndeliveredAlertAddUpAndLeaveItsAgeAlone(): void
    {
        $alert = $this->ofLockouts(2);
        $alert->recordFailedDelivery(new DateTimeImmutable(self::NOW));
        $due = $alert->nextAttemptAt();

        $latest = new DateTimeImmutable('2041-03-08T09:00:00+00:00');
        SystemClock::set(new FixedClock($latest));
        $alert->fold(new OwedLockouts(6, 3, $latest));

        $this->assertSame(5, $alert->occurrences());
        $this->assertSame($latest, $alert->lastOccurredAt());
        $this->assertSame((new DateTimeImmutable(self::NOW))->format('U'), $alert->createdAt()->format('U'));
        $this->assertSame([1, $due], [$alert->attempts(), $alert->nextAttemptAt()], 'the wait of a failure stands');

        $alert->fold(new OwedLockouts(7, 1, null));
        $this->assertNull($alert->lastOccurredAt(), 'the instant of an earlier one is not that of the latest');
    }

    /** What a delivery told goes, and what was folded in while the mail was in flight is owed anew. */
    #[Test]
    public function aDeliveryDischargesOnlyTheLockoutsItTold(): void
    {
        $told = $this->ofLockouts(2);
        $this->assertTrue($told->discharge(2, new DateTimeImmutable(self::NOW)));

        $grown = $this->ofLockouts(2);
        $grown->recordFailedDelivery(new DateTimeImmutable(self::NOW));
        $grown->fold(new OwedLockouts(9, 3, null));
        $later = new DateTimeImmutable('2041-03-09T00:00:00+00:00');

        $this->assertFalse($grown->discharge(2, $later));
        $this->assertSame(3, $grown->occurrences());
        $this->assertSame([$later, 0, $later], [$grown->createdAt(), $grown->attempts(), $grown->nextAttemptAt()]);
    }

    #[Test]
    public function anAlertAboutSomethingThatIsNotAnIdentityIdIsRefused(): void
    {
        $this->expectException(InvalidUuidException::class);

        OwedAdministratorAlert::owe(AdministratorAlertKind::SecondStepLock, 'not-a-uuid');
    }

    private function ofLockouts(int $count): OwedAdministratorAlert
    {
        return OwedAdministratorAlert::oweOfLockouts(
            self::USER_ID,
            FixedTenantContext::ORGANIZATION_ID,
            new OwedLockouts(3, $count, new DateTimeImmutable(self::NOW)),
        );
    }
}

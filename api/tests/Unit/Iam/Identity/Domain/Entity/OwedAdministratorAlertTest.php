<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Domain\Entity;

use DateInterval;
use DateTimeImmutable;
use Erpify\Iam\Identity\Domain\Entity\OwedAdministratorAlert;
use Erpify\Iam\Identity\Domain\Enum\AdministratorAlertKind;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Erpify\Tests\Double\Clock\FixedClock;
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

    #[Test]
    public function anAlertAboutSomethingThatIsNotAnIdentityIdIsRefused(): void
    {
        $this->expectException(InvalidUuidException::class);

        OwedAdministratorAlert::owe(AdministratorAlertKind::SecondStepLock, 'not-a-uuid');
    }
}

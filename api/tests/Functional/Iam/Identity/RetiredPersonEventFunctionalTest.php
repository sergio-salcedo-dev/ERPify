<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Domain\Event\UserDeactivated;
use Erpify\Shared\Event\Application\DomainEventDeserializer;
use Erpify\Shared\Event\Application\EventStore;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Nobody is retired any more, and the log keeps that somebody was: its rows are still read into their event.
 *
 * @internal
 */
#[CoversClass(UserDeactivated::class)]
final class RetiredPersonEventFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;

    private Connection $owner;

    private string $userId;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->owner = OwnerConnection::beside($this->service(Connection::class));
        $this->userId = Uuid::generate();
    }

    protected function tearDown(): void
    {
        $this->owner->executeStatement('DELETE FROM event_store WHERE aggregate_id = ?', [$this->userId]);
        parent::tearDown();
    }

    #[Test]
    public function aRowOfSomebodyRetiredIsStillReadIntoItsEvent(): void
    {
        $sequence = $this->owner->fetchOne(
            'INSERT INTO event_store (event_id, aggregate_id, aggregate_type, aggregate_version, event_name, '
            . 'event_version, payload, metadata, occurred_on, recorded_on) '
            . "VALUES (?, ?, 'Iam.Identity', 1, 'erpify.iam.identity.deactivated', 1, '{}', '{}', now(), now()) "
            . 'RETURNING sequence',
            [Uuid::generate(), $this->userId],
        );
        $this->assertIsInt($sequence);

        $read = [];

        foreach ($this->service(EventStore::class)->stream($sequence - 1, [UserDeactivated::eventName()], 1) as $row) {
            $read[] = $this->service(DomainEventDeserializer::class)->deserialize($row);
        }

        $this->assertCount(1, $read);
        $this->assertInstanceOf(UserDeactivated::class, $read[0]);
        $this->assertSame($this->userId, $read[0]->aggregateId());
    }
}

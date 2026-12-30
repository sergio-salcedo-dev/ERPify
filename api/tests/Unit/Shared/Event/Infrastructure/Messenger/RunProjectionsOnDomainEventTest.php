<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Event\Infrastructure\Messenger;

use Erpify\Backoffice\Bank\Domain\Event\BankDeletedDomainEvent;
use Erpify\Iam\Session\Domain\Event\SessionStarted;
use Erpify\Shared\Event\Application\DomainEventDeserializer;
use Erpify\Shared\Event\Application\EventStore;
use Erpify\Shared\Event\Application\ProjectionCheckpointStore;
use Erpify\Shared\Event\Application\ProjectionRunner;
use Erpify\Shared\Event\Application\Projector;
use Erpify\Shared\Event\Infrastructure\Messenger\RunProjectionsOnDomainEvent;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Unit\Shared\Persistence\Double\ImmediateTransactionManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(RunProjectionsOnDomainEvent::class)]
final class RunProjectionsOnDomainEventTest extends TestCase
{
    #[Test]
    public function itBringsForwardWhatConsumesTheDeliveredEventAndNothingElse(): void
    {
        $transactions = new ImmediateTransactionManager();

        $checkpointStore = $this->createStub(ProjectionCheckpointStore::class);
        $checkpointStore->method('lockAndRead')->willReturn(0);

        $eventStore = $this->createStub(EventStore::class);
        $eventStore->method('stream')->willReturn([]);

        $projector = $this->createStub(Projector::class);
        $projector->method('name')->willReturn('bank_count');
        $projector->method('subscribedTo')->willReturn([BankDeletedDomainEvent::eventName()]);

        $runner = new ProjectionRunner(
            $eventStore,
            $this->createStub(DomainEventDeserializer::class),
            $checkpointStore,
            $transactions,
            [$projector],
        );

        $trigger = new RunProjectionsOnDomainEvent($runner);

        $trigger(new SessionStarted(Uuid::generate(), Uuid::generate()));
        $this->assertSame(0, $transactions->committed);

        $trigger(new BankDeletedDomainEvent(Uuid::generate()));
        $this->assertSame(1, $transactions->committed);
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate;

use Erpify\Backoffice\Bank\Domain\Event\BankCreatedDomainEvent;
use Erpify\Iam\Session\Domain\Event\SessionStarted;
use Erpify\Shared\Event\Application\ProjectionRunner;
use Erpify\Shared\Event\Application\Projector;
use Erpify\Shared\Event\Domain\DomainEventMapper;
use Erpify\Tests\Functional\ResolvesContainerServices;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Sender\SendersLocatorInterface;
use Symfony\Component\Messenger\Transport\Sync\SyncTransport;

/**
 * No projector consumes an event that is handled where it is published. Such an event is projected inside the
 * transaction of a use case, so one organization's record that cannot be read, or a transaction that holds the
 * checkpoint, would stop whoever publishes it: anybody signing in, for the event of a session.
 *
 * Read from the compiled container: the projectors it collects and the senders it gives each event. A green says
 * nothing of a projector run by anything but the runner, nor of an event published with a stamp that names its sender.
 *
 * @internal
 */
#[CoversNothing]
final class ProjectedEventsAreRoutedGateTest extends KernelTestCase
{
    use ResolvesContainerServices;

    #[Test]
    public function everyEventAProjectorConsumesGoesToAWorker(): void
    {
        $consumed = [];

        /** @var iterable<Projector> $projectors */
        $projectors = (new ReflectionProperty(ProjectionRunner::class, 'projectors'))
            ->getValue($this->service(ProjectionRunner::class))
        ;

        foreach ($projectors as $projector) {
            $consumed = [...$consumed, ...$projector->subscribedTo()];
        }

        $this->assertContains(BankCreatedDomainEvent::eventName(), $consumed, 'the projectors were read');
        $this->assertSame([], $this->handledWherePublished($consumed));
    }

    #[Test]
    public function anEventHandledWhereItIsPublishedIsNamed(): void
    {
        $this->assertSame(
            [SessionStarted::eventName()],
            $this->handledWherePublished([BankCreatedDomainEvent::eventName(), SessionStarted::eventName()]),
        );
    }

    /**
     * @param list<string> $eventNames
     *
     * @return list<string>
     */
    private function handledWherePublished(array $eventNames): array
    {
        $mapper = $this->service(DomainEventMapper::class);
        $senders = self::getContainer()->get('messenger.senders_locator');
        $this->assertInstanceOf(SendersLocatorInterface::class, $senders);

        return \array_values(\array_filter($eventNames, static function (string $name) use ($mapper, $senders): bool {
            $event = (new ReflectionClass($mapper->classFor($name, 1)))->newInstanceWithoutConstructor();

            foreach ($senders->getSenders(new Envelope($event)) as $sender) {
                if (!$sender instanceof SyncTransport) {
                    return false;
                }
            }

            return true;
        }));
    }
}

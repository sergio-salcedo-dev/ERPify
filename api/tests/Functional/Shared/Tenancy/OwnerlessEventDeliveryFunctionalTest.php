<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Tenancy;

use Doctrine\DBAL\Connection;
use Erpify\Backoffice\Bank\Domain\Event\BankDeletedDomainEvent;
use Erpify\Shared\Tenancy\Infrastructure\Messenger\RefuseTenantlessDeliveryMiddleware;
use Erpify\Shared\Tenancy\Infrastructure\Messenger\TenantlessRefusal;
use Erpify\Shared\Tenancy\Infrastructure\Messenger\TenantStamp;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Database\OwnerConnection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\StampInterface;
use Throwable;

/**
 * A bank event queued by a release that did not record the organization, met by the application's own bus: which of its
 * middlewares answers decides whether Messenger keeps the message or deletes it.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(RefuseTenantlessDeliveryMiddleware::class)]
#[CoversClass(TenantlessRefusal::class)]
final class OwnerlessEventDeliveryFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;

    /**
     * @param class-string<Throwable> $kept
     * @param list<StampInterface>    $stamps
     */
    #[Test]
    #[DataProvider('provideItIsRefusedInTheWayThatKeepsItAndBeforeTheLogIsAskedCases')]
    public function itIsRefusedInTheWayThatKeepsItAndBeforeTheLogIsAsked(string $kept, array $stamps): void
    {
        $event = new BankDeletedDomainEvent(Uuid::generate());

        try {
            $this->service(MessageBusInterface::class)->dispatch(new Envelope($event, $stamps));
            $this->fail('The event was handled.');
        } catch (Throwable $throwable) {
            $this->assertInstanceOf($kept, $throwable);
        }

        $this->assertSame(0, OwnerConnection::beside($this->service(Connection::class))->fetchOne(
            'SELECT COUNT(*) FROM event_store WHERE event_id = :id',
            ['id' => $event->eventId()],
        ));
    }

    /**
     * @return iterable<string, array{class-string<Throwable>, list<StampInterface>}>
     */
    public static function provideItIsRefusedInTheWayThatKeepsItAndBeforeTheLogIsAskedCases(): iterable
    {
        $replay = [new SentToFailureTransportStamp('async'), new ReceivedStamp('failed')];

        yield 'delivered' => [UnrecoverableMessageHandlingException::class, [new ReceivedStamp('async')]];
        yield 'replayed' => [RecoverableMessageHandlingException::class, $replay];
        yield 'replayed, stamped by the release that knew the organization only as a stamp' => [
            RecoverableMessageHandlingException::class,
            [...$replay, new TenantStamp(FixedTenantContext::ORGANIZATION_ID)],
        ];
    }
}

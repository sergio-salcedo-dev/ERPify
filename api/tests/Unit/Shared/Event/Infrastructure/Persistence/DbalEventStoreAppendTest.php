<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Event\Infrastructure\Persistence;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Erpify\Backoffice\Bank\Domain\Event\BankCreatedDomainEvent;
use Erpify\Backoffice\Bank\Domain\Event\BankSnapshot;
use Erpify\Iam\Session\Domain\Event\SessionStarted;
use Erpify\Shared\Event\Application\DomainEventSerializer;
use Erpify\Shared\Event\Infrastructure\Persistence\DbalEventStore;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecurityOrganization;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * Pins the two decisions {@see DbalEventStore::append()} makes about what it writes and what it refuses to
 * promise. `payload` and `metadata` are each written as a JSON object whatever the envelope holds — an empty
 * PHP array encodes as `[]`, which would store a JSON array in a column every reader treats as an object. And
 * a stream UNIQUE violation propagates untranslated: `aggregate_version` is informative, so no retryable
 * answer is invented.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(DbalEventStore::class)]
final class DbalEventStoreAppendTest extends TestCase
{
    private RowSecurityOrganization $rowSecurity;

    #[Override]
    protected function setUp(): void
    {
        $this->rowSecurity = new RowSecurityOrganization(new ScopedTenantContext());
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('provideWritesBothJsonColumnsAsAJsonObjectCases')]
    public function testWritesBothJsonColumnsAsAJsonObject(array $data, string $expected): void
    {
        /** @var list<string> $verbs */
        $verbs = [];
        /** @var array<string, mixed> $inserted */
        $inserted = [];
        $connection = $this->connectionThatRunsTransactions();
        $connection->method('executeStatement')
            ->willReturnCallback(static function (string $sql, array $params) use (&$verbs, &$inserted): int {
                $verbs[] = \substr($sql, 0, 6);
                $inserted = $params;

                return 1;
            })
        ;

        $store = new DbalEventStore($connection, $this->serializerReturning($data, $data), $this->rowSecurity);
        $store->append($this->anEvent());

        $this->assertSame(['SELECT', 'SELECT', 'INSERT'], $verbs, 'the turn and the floor are taken before the insert');
        $this->assertSame($expected, $inserted['payload'] ?? null, 'payload');
        $this->assertSame($expected, $inserted['metadata'] ?? null, 'metadata');
        $this->assertSame(FixedTenantContext::ORGANIZATION_ID, $inserted['tenant_id'] ?? null, 'tenant_id');
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function provideWritesBothJsonColumnsAsAJsonObjectCases(): iterable
    {
        yield 'empty is an empty object' => [[], '{}'];
        yield 'keyed is an object' => [['correlation_id' => 'x'], '{"correlation_id":"x"}'];
        yield 'the coercion is top-level only' => [['x' => []], '{"x":[]}'];
    }

    public function testAnEventOfNoOrganizationTakesNoTurnAndNamesNone(): void
    {
        $statements = [];
        $connection = $this->connectionThatRunsTransactions();
        $connection->method('executeStatement')->willReturnCallback(
            static function (string $sql, array $params) use (&$statements): int {
                $statements[] = [$sql, $params];

                return 1;
            },
        );

        (new DbalEventStore($connection, $this->serializerReturning([], []), $this->rowSecurity))
            ->append(new SessionStarted(Uuid::generate(), Uuid::generate()))
        ;

        $this->assertCount(2, $statements);
        $this->assertStringContainsString('pg_advisory_xact_lock_shared', $statements[0][0], 'its floor');
        $this->assertStringStartsWith('INSERT', $statements[1][0]);
        $this->assertArrayHasKey('tenant_id', $statements[1][1]);
        $this->assertNull($statements[1][1]['tenant_id']);
    }

    /**
     * The key shows the sessions and memberships of a person as well as the stream, so it is on for the insert and not
     * for the serializer before it, and whoever had proven another one goes on with theirs.
     */
    public function testAnEventOfNobodyProvesItsAggregateForItsInsertAlone(): void
    {
        [$outer, $aggregateId] = [Uuid::generate(), Uuid::generate()];
        $keys = [];
        $note = function (string $when) use (&$keys): void {
            $keys[$when] = $this->rowSecurity->provenKey();
        };
        $connection = $this->connectionThatRunsTransactions();
        $connection->method('executeStatement')->willReturnCallback(static function (string $sql) use ($note): int {
            $note(\str_starts_with($sql, 'INSERT') ? 'insert' : 'floor');

            return 1;
        });
        $serializer = $this->createStub(DomainEventSerializer::class);
        $serializer->method('serialize')->willReturnCallback(static function () use ($note): array {
            $note('serialize');

            return ['payload' => [], 'metadata' => []];
        });
        $store = new DbalEventStore($connection, $serializer, $this->rowSecurity);

        $this->rowSecurity->provenBy($outer, static function () use ($store, $aggregateId, $note): void {
            $store->append(new SessionStarted($aggregateId, Uuid::generate()));
            $note('after');
        });

        $this->assertSame(
            ['serialize' => $outer, 'floor' => $outer, 'insert' => $aggregateId, 'after' => $outer],
            $keys,
        );
    }

    public function testAnEventOfAnOrganizationProvesNothing(): void
    {
        $keys = [];
        $connection = $this->connectionThatRunsTransactions();
        $connection->method('executeStatement')->willReturnCallback(function () use (&$keys): int {
            $keys[] = $this->rowSecurity->provenKey();

            return 1;
        });

        (new DbalEventStore($connection, $this->serializerReturning([], []), $this->rowSecurity))
            ->append($this->anEvent())
        ;

        $this->assertSame(\array_fill(0, 3, RowSecurityOrganization::NONE), $keys);
    }

    public function testAStreamUniqueViolationPropagatesUntranslated(): void
    {
        $violation = $this->createStub(UniqueConstraintViolationException::class);
        $connection = $this->connectionThatRunsTransactions();
        $connection->method('executeStatement')->willThrowException($violation);

        $store = new DbalEventStore($connection, $this->serializerReturning([], []), $this->rowSecurity);

        $this->expectExceptionObject($violation);

        $store->append($this->anEvent());
    }

    private function connectionThatRunsTransactions(): Connection&Stub
    {
        $connection = $this->createStub(Connection::class);
        $isActive = false;
        $connection->method('isTransactionActive')->willReturnCallback(
            static function () use (&$isActive): bool {
                return $isActive;
            },
        );
        $connection->method('transactional')->willReturnCallback(
            static function (Closure $act) use ($connection, &$isActive): mixed {
                $isActive = true;

                return $act($connection);
            },
        );

        return $connection;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $metadata
     */
    private function serializerReturning(array $payload, array $metadata): DomainEventSerializer
    {
        $serializer = $this->createStub(DomainEventSerializer::class);
        $serializer->method('serialize')->willReturn(['payload' => $payload, 'metadata' => $metadata]);

        return $serializer;
    }

    private function anEvent(): BankCreatedDomainEvent
    {
        $now = '2026-01-01T00:00:00+00:00';

        return (new BankCreatedDomainEvent(Uuid::generate(), new BankSnapshot('Bank', 'BANK', $now, $now)))
            ->ofOrganization(FixedTenantContext::ORGANIZATION_ID)
        ;
    }
}

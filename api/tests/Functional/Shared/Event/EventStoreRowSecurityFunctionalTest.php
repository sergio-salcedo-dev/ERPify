<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Event;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Erpify\Iam\Session\Domain\Event\SessionRevoked;
use Erpify\Iam\Session\Domain\Event\SessionStarted;
use Erpify\Shared\Event\Application\EventStore;
use Erpify\Shared\Event\Application\SubjectPseudonym;
use Erpify\Shared\Event\Application\SubjectPseudonymisation;
use Erpify\Shared\Event\Infrastructure\Persistence\DbalEventStore;
use Erpify\Shared\Event\Infrastructure\Persistence\DbalEventStoreSubjectAnonymiser;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\ResolvesRowSecurity;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What the event log answers and accepts on the application's own connection: an organization its rows, nobody the
 * rows of nobody, and three reaches beyond that, each open for one statement alone. A key that is proven shows the
 * stream of nobody with that id, a projection the events of its names, and an erasure the rows that name the person.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(DbalEventStore::class)]
#[CoversClass(DbalEventStoreSubjectAnonymiser::class)]
final class EventStoreRowSecurityFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;
    use ResolvesRowSecurity;

    private const string BANK = 'Backoffice.Bank';

    private const string IDENTITY = 'Iam.Identity';

    private const string CREATED = 'probe.created';

    private const string OTHER = 'probe.other';

    private Connection $connection;

    private Connection $owner;

    private string $mine;

    private string $theirs;

    private string $person;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = $this->service(Connection::class);
        $this->owner = OwnerConnection::beside($this->connection);
        $this->owner->executeStatement('TRUNCATE event_store');
        [$this->mine, $this->theirs, $this->person] = [Uuid::generate(), Uuid::generate(), Uuid::generate()];

        foreach ([$this->mine, $this->theirs] as $organization) {
            $this->owner->executeStatement(
                "INSERT INTO organization (id, name, created_at, updated_at) VALUES (?, 'Probe', now(), now())",
                [$organization],
            );
        }
    }

    protected function tearDown(): void
    {
        $this->service(ScopedTenantContext::class)->leave();
        $this->owner->executeStatement('TRUNCATE event_store');
        $this->owner->executeStatement('DELETE FROM organization WHERE id IN (?, ?)', [$this->mine, $this->theirs]);
        parent::tearDown();
    }

    #[Test]
    public function anOrganizationReadsItsRowsAndNobodyThoseOfNobody(): void
    {
        $own = $this->plant($this->mine, self::BANK, self::CREATED);
        $this->plant($this->theirs, self::BANK, self::CREATED);
        $this->plant(null, self::IDENTITY, self::OTHER);

        $this->assertSame([], $this->visible(), 'with nobody in context');

        $this->enter($this->mine);
        $this->assertSame([$own], $this->visible());
    }

    /** The key opens rows of people in other tables too, so what it shows here is no more than that one stream. */
    #[Test]
    public function aProvenKeyShowsTheStreamOfNobodyWithThatIdAndNoRowOfAnOrganization(): void
    {
        $stream = $this->plant(null, self::IDENTITY, self::OTHER, $this->person);
        $this->plant(null, self::IDENTITY, self::OTHER);
        $this->plant($this->theirs, 'Iam.Invitation', self::OTHER, $this->person);
        $naming = $this->plant(null, 'Iam.Session', self::OTHER, payload: ['userId' => $this->person]);

        $shown = $this->rowSecurity()->provenBy($this->person, $this->visible(...));

        $this->assertSame([$stream], $shown);
        $this->assertNotContains($naming, $shown, 'an event that merely names the person');
        $this->assertSame([], $this->visible());
    }

    #[Test]
    public function aProjectionReadsTheEventsOfItsNamesInEveryOrganizationAndNoOthers(): void
    {
        $first = $this->plant($this->theirs, self::BANK, self::CREATED);
        $this->plant($this->theirs, self::BANK, self::OTHER);
        $second = $this->plant($this->mine, self::BANK, self::CREATED);
        $this->plant(null, self::IDENTITY, self::OTHER);

        $this->assertSame([$first, $second], $this->streamed([self::CREATED], 10), 'with nobody in context');
        $this->enter($this->mine);
        $this->assertSame([$first, $second], $this->streamed([self::CREATED], 10));
        $this->assertSame([$first], $this->streamed([self::CREATED], 1));
        $this->assertSame([$second], $this->visible(), 'and it is over once the page is read');
    }

    /** The caller goes on with other work between two events of a page, and that work has no reach. */
    #[Test]
    public function theReachOfAProjectionIsOverBeforeItsFirstEventIsHandedOver(): void
    {
        $planted = $this->plant($this->theirs, self::BANK, self::CREATED);
        $seen = [];

        foreach ($this->service(EventStore::class)->stream(0, [self::CREATED], 10) as $event) {
            $seen[$event->eventId] = $this->visible();
        }

        $this->assertSame([$planted => []], $seen);
        $this->assertNull($this->connection->fetchOne('SELECT events_being_projected()'));
    }

    #[DataProvider('provideARowIsWrittenForTheOrganizationInContextOrForNobodyCases')]
    #[Test]
    public function aRowIsWrittenForTheOrganizationInContextOrForNobody(
        string $context,
        string $row,
        bool $isTaken,
    ): void {
        if ('mine' === $context) {
            $this->enter($this->mine);
        }

        $organization = match ($row) {
            'mine' => $this->mine,
            'theirs' => $this->theirs,
            default => null,
        };

        $type = null === $organization ? self::IDENTITY : self::BANK;
        $write = fn (): string => $this->plant($organization, $type, self::CREATED, on: $this->connection);

        if ($isTaken) {
            $write();
            $this->assertSame(1, $this->owner->fetchOne('SELECT COUNT(*) FROM event_store'));

            return;
        }

        $this->assertRefused('42501', $write);
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function provideARowIsWrittenForTheOrganizationInContextOrForNobodyCases(): iterable
    {
        yield 'its own' => ['mine', 'mine', true];
        yield "another's" => ['mine', 'theirs', false];
        yield "somebody's, with nobody in context" => ['nobody', 'theirs', false];
        yield "nobody's, with nobody in context" => ['nobody', 'nobody', true];
        yield "nobody's, with an organization in context" => ['mine', 'nobody', true];
    }

    /** It answers with an error and not with nothing: an erasure that forgot its reach would report a success. */
    #[Test]
    public function nothingRewritesTheLogButTheErasureOfAPersonAndNothingDeletesFromIt(): void
    {
        $this->plant($this->mine, self::BANK, self::CREATED);
        $this->enter($this->mine);

        foreach (['UPDATE event_store SET recorded_on = now()', 'DELETE FROM event_store'] as $statement) {
            $this->assertRefused('42501', fn (): int|string => $this->connection->executeStatement($statement));
        }

        $this->assertRefused('42501', fn (): int|string => $this->rowSecurity()->provenBy(
            $this->mine,
            fn (): int|string => $this->connection->executeStatement('UPDATE event_store SET recorded_on = now()'),
        ));
    }

    #[Test]
    public function anErasureReachesTheRowsOfAPersonInEveryOrganizationAndInNone(): void
    {
        $this->plant($this->mine, 'Iam.Invitation', self::OTHER, $this->person);
        $this->plant($this->theirs, self::BANK, self::OTHER, payload: ['by' => \strtoupper($this->person)]);
        $this->plant(null, 'Iam.Session', self::OTHER, payload: ['userId' => $this->person]);
        $untouched = $this->plant($this->theirs, self::BANK, self::OTHER);
        $this->enter($this->mine);
        $pseudonym = Uuid::generate();

        $rewritten = $this->service(DbalEventStoreSubjectAnonymiser::class)->anonymise(SubjectPseudonymisation::of(
            subjectId: $this->person,
            pseudonym: SubjectPseudonym::fromString($pseudonym),
        ));

        $this->assertSame(3, $rewritten);
        $this->assertSame([$untouched], $this->owner->fetchFirstColumn(
            'SELECT event_id FROM event_store WHERE to_jsonb(event_store)::text NOT ILIKE ?',
            ['%' . $pseudonym . '%'],
        ));
        $this->assertNull($this->connection->fetchOne('SELECT people_being_erased()'));
    }

    /** The version of a stream of nobody is read off its own rows, which only the key of its id shows. */
    #[Test]
    public function aStreamOfNobodyIsNumberedAndWrittenOnceWhoeverIsInContext(): void
    {
        $this->enter($this->mine);
        $store = $this->service(EventStore::class);
        $started = new SessionStarted($this->person, Uuid::generate());

        foreach ([$started, new SessionRevoked($this->person, Uuid::generate()), $started] as $event) {
            $store->append($event);
        }

        $this->assertSame([1, 2], $this->owner->fetchFirstColumn(
            'SELECT aggregate_version FROM event_store ORDER BY sequence',
        ));
        $this->assertNull($this->connection->fetchOne('SELECT proven_key()'));
    }

    #[Test]
    public function theLogKeepsTheOrganizationsItNames(): void
    {
        $this->plant($this->mine, self::BANK, self::CREATED);

        $this->assertRefused('23503', fn (): int|string => $this->owner->executeStatement(
            'DELETE FROM organization WHERE id = ?',
            [$this->mine],
        ));
        $this->assertRefused('23503', fn (): string => $this->plant(Uuid::generate(), self::BANK, self::CREATED));
    }

    private function assertRefused(string $sqlState, callable $statement): void
    {
        try {
            $statement();
        } catch (DriverException $driverException) {
            $this->assertSame($sqlState, $driverException->getSQLState(), $driverException->getMessage());

            return;
        }

        $this->fail('The database took it.');
    }

    /**
     * @param list<string> $names
     *
     * @return list<string>
     */
    private function streamed(array $names, int $limit): array
    {
        $ids = [];

        foreach ($this->service(EventStore::class)->stream(0, $names, $limit) as $event) {
            $ids[] = $event->eventId;
        }

        return $ids;
    }

    /**
     * @return list<mixed> the ids of the events a statement that names no organization reads
     */
    private function visible(): array
    {
        return $this->connection->fetchFirstColumn('SELECT event_id FROM event_store ORDER BY sequence');
    }

    private function enter(string $organizationId): void
    {
        $this->service(ScopedTenantContext::class)->enter($organizationId);
    }

    /**
     * @param array<string, string> $payload
     */
    private function plant(
        ?string $organizationId,
        string $type,
        string $name,
        ?string $aggregateId = null,
        array $payload = [],
        ?Connection $on = null,
    ): string {
        $id = Uuid::generate();
        ($on ?? $this->owner)->executeStatement(
            'INSERT INTO event_store (event_id, aggregate_id, aggregate_type, aggregate_version, event_name, '
            . 'payload, metadata, tenant_id, occurred_on, recorded_on) '
            . "VALUES (?, ?, ?, 1, ?, ?, '{}', ?, now(), now())",
            [
                $id,
                $aggregateId ?? Uuid::generate(),
                $type,
                $name,
                \json_encode((object) $payload, JSON_THROW_ON_ERROR),
                $organizationId,
            ],
        );

        return $id;
    }
}

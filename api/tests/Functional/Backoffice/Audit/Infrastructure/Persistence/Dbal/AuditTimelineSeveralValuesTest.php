<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Backoffice\Audit\Infrastructure\Persistence\Dbal;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Erpify\Backoffice\Audit\Domain\AuditTimelineEntry;
use Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal\AuditTimelineFilterApplier;
use Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal\DbalAuditTimelineRepository;
use Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal\OrganizationActions;
use Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal\SeveralValues;
use Erpify\Shared\Search\Domain\Filter;
use Erpify\Shared\Search\Domain\FilterOperator;
use Erpify\Shared\Search\Domain\Filters;
use Erpify\Shared\Search\Domain\NavigationDirection;
use Erpify\Shared\Search\Domain\Page;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Erpify\Shared\Search\Domain\SortDirection;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\FieldMapping;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\SearchFieldMap;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Reading several values one by one gives the rows, and the order, that asking for any of them does: over instants
 * shared by rows of every value, page after page, both ways.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the timeline and the vocabulary of the search it is asked
 *
 * @internal
 */
#[CoversClass(SeveralValues::class)]
final class AuditTimelineSeveralValuesTest extends KernelTestCase
{
    use ResolvesContainerServices;
    use SeatsAnOrganization;

    private const int PAGE_SIZE = 7;

    private Connection $connection;

    private DbalAuditTimelineRepository $timeline;

    private string $organizationId;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = $this->service(Connection::class);
        $this->timeline = $this->service(DbalAuditTimelineRepository::class);
        $this->connection->beginTransaction();
        $this->seed($this->enterOrganization(Uuid::generate()));
        $this->organizationId = $this->enterOrganization(Uuid::generate());
        $this->seed($this->organizationId);
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        parent::tearDown();
    }

    /**
     * @param non-empty-list<string> $values
     */
    #[DataProvider('provideThePagesAreThoseOfAskingForAnyOfThemCases')]
    #[Test]
    public function thePagesAreThoseOfAskingForAnyOfThem(
        SortDirection $direction,
        string $field,
        string $column,
        array $values,
        ?string $since,
    ): void {
        $filters = [Filter::in($field, $values)];

        if (null !== $since) {
            $filters[] = Filter::gte('occurredOn', $since);
        }

        $expected = $this->connection->fetchFirstColumn(
            \sprintf(
                'SELECT id FROM audit_log WHERE organization_id = :organization AND %1$s IN (:values) '
                . 'AND occurred_on >= CAST(:since AS TIMESTAMPTZ) ORDER BY occurred_on %2$s, id %2$s',
                $column,
                $direction->value,
            ),
            ['organization' => $this->organizationId, 'values' => $values, 'since' => $since ?? '-infinity'],
            ['values' => ArrayParameterType::STRING],
        );
        $this->assertGreaterThan(2 * self::PAGE_SIZE, \count($expected));

        $pages = [];
        $cursor = null;

        do {
            $page = $this->page($filters, $direction, $cursor);
            $pages[] = $this->ids($page);
            $cursor = $page->nextCursor;
        } while ($page->hasNext);

        $this->assertSame($expected, \array_merge(...$pages));

        foreach (\array_reverse(\array_slice($pages, 0, -1)) as $earlier) {
            $page = $this->page($filters, $direction, $page->prevCursor, NavigationDirection::Before);
            $this->assertSame($earlier, $this->ids($page));
        }
    }

    /**
     * @return iterable<string, array{SortDirection, string, string, non-empty-list<string>, ?string}>
     */
    public static function provideThePagesAreThoseOfAskingForAnyOfThemCases(): iterable
    {
        foreach (SortDirection::cases() as $direction) {
            yield 'actions, ' . $direction->value => [$direction, 'action', 'action', ['A_0', 'A_1'], null];
            yield 'one of them twice and one of nobody, ' . $direction->value => [
                $direction, 'action', 'action', ['A_2', 'NO_SUCH', 'A_0', 'A_2'], null,
            ];
            yield 'since an instant several share, ' . $direction->value => [
                $direction, 'action', 'action', ['A_0', 'A_1', 'A_2'], '2026-03-01T12:02:00+00:00',
            ];
            yield 'levels, ' . $direction->value => [$direction, 'level', 'level', ['security', 'change'], null];
            yield 'kinds of actor, ' . $direction->value => [
                $direction, 'actorType', 'actor_type', ['user', 'system'], null,
            ];
            yield 'types of record, ' . $direction->value => [
                $direction, 'resourceType', 'resource_type', ['T_0', 'T_1'], null,
            ];
        }
    }

    /** As the owner, whom no policy holds: one would hide a statement that forgot its organization. */
    #[Test]
    public function eachValueIsReadWithinTheOrganization(): void
    {
        $owner = OwnerConnection::openBeside($this->connection);
        $owner->beginTransaction();

        try {
            $organizations = [Uuid::generate(), Uuid::generate()];

            foreach ($organizations as $organization) {
                $owner->executeStatement(
                    'INSERT INTO organization (id, name, created_at, updated_at) '
                    . "VALUES (CAST(? AS UUID), 'Functional', NOW(), NOW())",
                    [$organization],
                );
                $this->seed($organization, $owner);
            }

            $expected = $owner->fetchFirstColumn(
                "SELECT id FROM audit_log WHERE organization_id = ? AND action IN ('A_0', 'A_1') "
                . 'ORDER BY occurred_on DESC, id DESC LIMIT ' . self::PAGE_SIZE,
                [$organizations[0]],
            );
            $page = $this->timeline->overSnapshotOf($owner)->search($organizations[0], new SearchCriteria(
                limit: self::PAGE_SIZE,
                filters: new Filters(Filter::in('action', ['A_0', 'A_1'])),
                sort: 'occurredOn',
                direction: SortDirection::DESC,
            ));

            $this->assertCount(self::PAGE_SIZE, $expected);
            $this->assertSame($expected, $this->ids($page));
        } finally {
            $owner->rollBack();
            $owner->close();
        }
    }

    #[DataProvider('provideSeveralValuesAreLeftToTheCallerWhenAnIndexHoldsEachInOrderCases')]
    #[Test]
    public function severalValuesAreLeftToTheCallerWhenAnIndexHoldsEachInOrder(
        ?SeveralValues $expected,
        Filter ...$filters,
    ): void {
        $queryBuilder = $this->connection->createQueryBuilder()->select('a.id')->from('audit_log', 'a');

        $several = (new AuditTimelineFilterApplier(new OrganizationActions($this->connection)))->apply(
            $queryBuilder,
            new Filters(...$filters),
            new SearchFieldMap([
                'action' => new FieldMapping('a.action', operators: [FilterOperator::In]),
                'level' => new FieldMapping('a.level', operators: [FilterOperator::Eq, FilterOperator::In]),
                'actorId' => new FieldMapping('a.actor_id', operators: [FilterOperator::In], requiresUuidValues: true),
                'occurredOn' => new FieldMapping(
                    'a.occurred_on',
                    operators: [FilterOperator::Gte, FilterOperator::Lt],
                    requiresDateTimeValues: true,
                ),
            ]),
            $this->organizationId,
        );

        $this->assertSame(\serialize($expected), \serialize($several));
        $this->assertSame(
            $expected instanceof SeveralValues,
            !\str_contains($queryBuilder->getSQL(), ' IN ('),
            'a filter is applied or handed over, never both nor neither',
        );
    }

    /**
     * @return iterable<string, list<Filter|SeveralValues|null>>
     */
    public static function provideSeveralValuesAreLeftToTheCallerWhenAnIndexHoldsEachInOrderCases(): iterable
    {
        $two = Filter::in('action', ['ONE', 'TWO']);
        $most = \array_map(static fn (int $i): string => 'A' . $i, \range(1, SeveralValues::MAX));

        yield 'each value once' => [
            new SeveralValues('a.action', ['ONE', 'TWO']), Filter::in('action', ['ONE', 'TWO', 'ONE']),
        ];
        yield 'within dates' => [
            new SeveralValues('a.action', ['ONE', 'TWO']),
            Filter::gte('occurredOn', '2026-03-01T12:02:00+00:00'),
            $two,
            Filter::lt('occurredOn', '2026-03-01T12:02:00+00:00'),
        ];
        yield 'as many as the wire admits' => [new SeveralValues('a.action', $most), Filter::in('action', $most)];
        yield 'more than that' => [null, Filter::in('action', [...$most, 'ONE_MORE'])];
        yield 'one value' => [null, Filter::in('action', ['ONE', 'ONE'])];
        yield 'beside another condition' => [null, $two, Filter::eq('level', 'security')];
        yield 'beside another list' => [null, $two, Filter::in('level', ['security', 'change'])];
        yield 'a column with no such index' => [
            null,
            Filter::in('actorId', ['11111111-1111-7111-8111-111111111111', '22222222-2222-7222-8222-222222222222']),
        ];
    }

    /**
     * @param list<Filter> $filters
     *
     * @return Page<AuditTimelineEntry>
     */
    private function page(
        array $filters,
        SortDirection $direction,
        ?string $cursor,
        NavigationDirection $routing = NavigationDirection::After,
    ): Page {
        return $this->timeline->search($this->organizationId, new SearchCriteria(
            cursor: $cursor,
            routingDirection: $routing,
            limit: self::PAGE_SIZE,
            filters: new Filters(...$filters),
            sort: 'occurredOn',
            direction: $direction,
        ));
    }

    /**
     * @param Page<AuditTimelineEntry> $page
     *
     * @return list<string>
     */
    private function ids(Page $page): array
    {
        return \array_map(static fn (AuditTimelineEntry $entry): string => $entry->id, $page->items);
    }

    /** 60 rows over five instants, so each instant is shared by rows of every value, and some rows have no type. */
    private function seed(string $organizationId, ?Connection $connection = null): void
    {
        ($connection ?? $this->connection)->executeStatement(
            'INSERT INTO audit_log (id, organization_id, level, action, actor_type, actor_id, correlation_id, '
            . 'resource_type, metadata, occurred_on) SELECT gen_random_uuid(), CAST(? AS UUID), '
            . "(ARRAY['security', 'change', 'activity'])[1 + g % 3], 'A_' || g % 4, "
            . "(ARRAY['user', 'system', 'anonymous'])[1 + g % 3], CASE WHEN g % 3 = 0 THEN gen_random_uuid() END, "
            . 'gen_random_uuid(), '
            . "CASE WHEN g % 4 < 3 THEN 'T_' || g % 4 END, '{}'::jsonb, "
            . "TIMESTAMPTZ '2026-03-01 12:00:00+00' + (g % 5) * interval '1 minute' FROM generate_series(1, 60) g",
            [$organizationId],
        );
    }
}

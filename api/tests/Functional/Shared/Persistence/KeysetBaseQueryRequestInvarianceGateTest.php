<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal\AuditTimelineKeysetPaginator;
use Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal\DbalAuditTimelineRepository;
use Erpify\Backoffice\Bank\Infrastructure\Persistence\Doctrine\DoctrineBankRepository;
use Erpify\Backoffice\BankAccount\Infrastructure\Persistence\Doctrine\DoctrineBankAccountCollectionSearchRepository;
use Erpify\Backoffice\BankAccount\Infrastructure\Persistence\Doctrine\DoctrineBankAccountSearchRepository;
use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\DoctrineDocumentListingRepository;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DoctrineUserSearchRepository;
use Erpify\Shared\Search\Domain\Exception\InvalidCursor;
use Erpify\Shared\Search\Domain\Filter;
use Erpify\Shared\Search\Domain\Filters;
use Erpify\Shared\Search\Domain\NavigationDirection;
use Erpify\Shared\Search\Domain\PaginationMode;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Erpify\Shared\Search\Domain\SortDirection;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\DoctrineSearchEngine;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\Shared\Persistence\Fixtures\QueryTextReads;
use Erpify\Tests\Functional\Shared\Persistence\Fixtures\ReadRecordingConnection;
use Erpify\Tests\Functional\Shared\Persistence\Fixtures\ReadRecordingEntityManager;
use Erpify\Tests\Support\ConstructorDependents;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A keyset cursor is bound to the text of the base query its repository authored: the ORM engine seals the
 * DQL, the audit timeline seals the SQL. That binding only works while the text is the same for the request
 * that mints a cursor and for every request that follows it, so a repository whose base query moves with the
 * request rejects its own page 2 with a 422.
 *
 * This drives every repository that holds a keyset entry point, through its real search method against
 * Postgres, with requests that differ in filters, sort, direction, page size, pagination mode, navigation
 * direction, cursor and scope id, and requires the sealed text to be one and the same for all of them. It
 * also refuses a positional placeholder in that text: a base query binds by name, because a positional
 * index is numbered by whatever else the request adds.
 *
 * The holders are derived from the constructors under `api/src`, and {@see self::REQUESTS} must name exactly
 * that set: a new repository cannot join unexamined, and a walk that stops finding them fails rather than
 * passing over an empty universe.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversNothing]
final class KeysetBaseQueryRequestInvarianceGateTest extends KernelTestCase
{
    /** @var list<class-string> the two services that seal a base query's text into a cursor fingerprint */
    private const array ENTRY_POINTS = [DoctrineSearchEngine::class, AuditTimelineKeysetPaginator::class];

    /**
     * One sortable field and one filter each repository accepts, so the varied requests run to completion
     * instead of stopping at an unknown field. `filter` is `null` where the repository exposes none.
     *
     * @var array<class-string, array{sort: string, filter: array{string, string}|null}>
     */
    private const array REQUESTS = [
        DbalAuditTimelineRepository::class => ['sort' => 'occurredOn', 'filter' => ['level', 'change']],
        DoctrineBankRepository::class => ['sort' => 'name', 'filter' => ['name', 'acme']],
        DoctrineBankAccountCollectionSearchRepository::class => [
            'sort' => 'holderName',
            'filter' => ['holderName', 'acme'],
        ],
        DoctrineBankAccountSearchRepository::class => ['sort' => 'holderName', 'filter' => null],
        DoctrineDocumentListingRepository::class => ['sort' => 'createdAt', 'filter' => ['state', 'ready']],
        DoctrineUserSearchRepository::class => ['sort' => 'email', 'filter' => ['email', 'acme']],
    ];

    private QueryTextReads $reads;

    private ReadRecordingConnection $connection;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();

        $this->reads = new QueryTextReads();
        $this->connection = ReadRecordingConnection::like($this->service(Connection::class), $this->reads);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
        parent::tearDown();
    }

    #[Test]
    public function everyHolderOfAKeysetEntryPointIsDriven(): void
    {
        $holders = [];

        foreach (self::ENTRY_POINTS as $entryPoint) {
            $holders = [...$holders, ...ConstructorDependents::of($entryPoint)];
        }

        \sort($holders);
        $driven = \array_keys(self::REQUESTS);
        \sort($driven);

        $this->assertSame(
            $holders,
            $driven,
            'REQUESTS must name exactly the classes under api/src whose constructor takes a keyset entry point.',
        );
    }

    /**
     * @param class-string               $repository
     * @param array{string, string}|null $filter
     */
    #[Test]
    #[DataProvider('provideTheSealedBaseQueryIsTheSameTextForEveryRequestCases')]
    public function theSealedBaseQueryIsTheSameTextForEveryRequest(
        string $repository,
        string $sort,
        ?array $filter,
    ): void {
        $subject = $this->build($repository);
        $search = $this->searchMethodOf($subject);
        $texts = [];

        foreach ($this->requests($sort, $filter) as $label => $criteria) {
            try {
                $search->invokeArgs($subject, $this->argumentsFor($search, $criteria));
                $this->assertNull($criteria->cursor, \sprintf('The "%s" request must reject its cursor.', $label));
            } catch (InvalidCursor) {
                $this->assertNotNull($criteria->cursor, \sprintf('The "%s" request carries no cursor.', $label));
            }

            $text = $this->reads->takeFirst();
            $this->assertNotNull($text, \sprintf('The "%s" request read no base query text.', $label));
            $this->assertStringNotContainsString(
                '?',
                $text,
                \sprintf('%s binds its base query by position; a base query binds by name.', $repository),
            );
            $texts[$label] = $text;
        }

        $this->assertCount(
            1,
            \array_unique($texts),
            \sprintf(
                '%s authors a base query that moves with the request, so a cursor it mints is rejected on the '
                . "follow-up:\n%s",
                $repository,
                \var_export($texts, true),
            ),
        );
    }

    /**
     * @return iterable<string, array{class-string, string, array{string, string}|null}>
     */
    public static function provideTheSealedBaseQueryIsTheSameTextForEveryRequestCases(): iterable
    {
        foreach (self::REQUESTS as $repository => $request) {
            yield $repository => [$repository, $request['sort'], $request['filter']];
        }
    }

    /**
     * @param array{string, string}|null $filter
     *
     * @return array<string, SearchCriteria>
     */
    private function requests(string $sort, ?array $filter): array
    {
        $filters = null === $filter ? Filters::none() : Filters::fromList([Filter::eq(...$filter)]);

        return [
            'bare' => new SearchCriteria(),
            'one row a page' => new SearchCriteria(limit: 1),
            'largest page' => new SearchCriteria(limit: SearchCriteria::MAX_LIMIT),
            'sorted ascending' => new SearchCriteria(sort: $sort, direction: SortDirection::ASC),
            'sorted descending' => new SearchCriteria(sort: $sort, direction: SortDirection::DESC),
            'filtered' => new SearchCriteria(filters: $filters),
            'filtered, sorted and sized' => new SearchCriteria(
                limit: 7,
                filters: $filters,
                sort: $sort,
                direction: SortDirection::DESC,
            ),
            'with a total' => new SearchCriteria(paginationMode: PaginationMode::DETAILED),
            'walking backwards' => new SearchCriteria(routingDirection: NavigationDirection::Before),
            'following a cursor' => new SearchCriteria(cursor: 'not-a-cursor-this-deployment-minted'),
        ];
    }

    /**
     * The repository as the container would wire it, except that the manager or connection it authors its
     * base query on is the recording one.
     *
     * @param class-string $class
     */
    private function build(string $class): object
    {
        $arguments = [];

        foreach ((new ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $parameter) {
            $type = $this->classOf($parameter);

            $arguments[] = match (true) {
                EntityManagerInterface::class === $type => new ReadRecordingEntityManager(
                    $this->service(EntityManagerInterface::class),
                    $this->reads,
                ),
                Connection::class === $type => $this->connection,
                self::getContainer()->has($type) => self::getContainer()->get($type),
                default => $this->build($type),
            };
        }

        return new $class(...$arguments);
    }

    private function searchMethodOf(object $repository): ReflectionMethod
    {
        $searches = \array_values(\array_filter(
            (new ReflectionClass($repository))->getMethods(ReflectionMethod::IS_PUBLIC),
            fn (ReflectionMethod $method): bool => \in_array(
                SearchCriteria::class,
                \array_map($this->typeOf(...), $method->getParameters()),
                true,
            ),
        ));

        $this->assertCount(
            1,
            $searches,
            \sprintf('%s must expose exactly one public method taking the search criteria.', $repository::class),
        );

        return $searches[0];
    }

    /**
     * The criteria, and a fresh id for every scope the method is keyed by: two scopes of one route share a
     * base query, so its text may hold the placeholder and never the value.
     *
     * @return list<mixed>
     */
    private function argumentsFor(ReflectionMethod $search, SearchCriteria $criteria): array
    {
        return \array_map(
            fn (ReflectionParameter $parameter): mixed => match ($this->typeOf($parameter)) {
                SearchCriteria::class => $criteria,
                'string' => Uuid::generate(),
                default => $this->fail(\sprintf(
                    '%s::%s() takes $%s, which this gate does not know how to vary.',
                    $search->class,
                    $search->name,
                    $parameter->name,
                )),
            },
            $search->getParameters(),
        );
    }

    private function typeOf(ReflectionParameter $parameter): ?string
    {
        $type = $parameter->getType();

        return $type instanceof ReflectionNamedType ? $type->getName() : null;
    }

    /**
     * @return class-string
     */
    private function classOf(ReflectionParameter $parameter): string
    {
        $type = $this->typeOf($parameter);

        if (null === $type || (!\class_exists($type) && !\interface_exists($type))) {
            $this->fail(\sprintf('Cannot wire $%s: it is not typed by a single class.', $parameter->name));
        }

        return $type;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    private function service(string $id): object
    {
        $service = self::getContainer()->get($id);
        $this->assertInstanceOf($id, $service);

        return $service;
    }
}

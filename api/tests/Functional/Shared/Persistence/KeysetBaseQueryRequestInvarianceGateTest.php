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
use Erpify\Organization\Membership\Infrastructure\Persistence\Doctrine\DoctrineOrganizationMemberSearchRepository;
use Erpify\Shared\Search\Domain\Exception\InvalidCursor;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\DoctrineSearchEngine;
use Erpify\Shared\Search\Infrastructure\Persistence\Keyset\KeysetPaginator;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\Shared\Persistence\Fixtures\FieldMapDerivedRequests;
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
 * Postgres, and requires the first text read off each query builder it creates to be one and the same for
 * every request. The requests are derived from the repository's own field maps — every sortable field in
 * both directions, every filterable field under every operator it admits, all of its filters at once — plus
 * page size, pagination mode, navigation direction, a cursor and a fresh scope id each time. It also refuses a
 * positional placeholder in that text: a base query binds by name, because a positional index is numbered by
 * whatever else the request adds.
 *
 * Nothing here is a free list. The entry points are the holders of {@see KeysetPaginator}, the repositories
 * are the holders of an entry point, and {@see self::ENTRY_POINTS} and {@see self::REPOSITORIES} must each
 * equal what the constructors under `api/src` say: a new front or a new repository cannot join unexamined,
 * and a walk that stops finding them fails rather than passing over an empty universe.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversNothing]
final class KeysetBaseQueryRequestInvarianceGateTest extends KernelTestCase
{
    /** @var list<class-string> the services that seal a base query's text into a cursor fingerprint */
    private const array ENTRY_POINTS = [AuditTimelineKeysetPaginator::class, DoctrineSearchEngine::class];

    /** @var list<class-string> */
    private const array REPOSITORIES = [
        DbalAuditTimelineRepository::class,
        DoctrineBankRepository::class,
        DoctrineBankAccountCollectionSearchRepository::class,
        DoctrineBankAccountSearchRepository::class,
        DoctrineDocumentListingRepository::class,
        DoctrineOrganizationMemberSearchRepository::class,
        DoctrineUserSearchRepository::class,
    ];

    /**
     * A `?` that binds by position: DQL's `?1` and SQL's lone `?`. A doubled `??` is DBAL's escape for the
     * Postgres JSON operators (`?`, `?|`, `?&`) and binds nothing; quoted literals are removed before matching.
     */
    private const string POSITIONAL_PLACEHOLDER = '/(?<!\?)\?(?!\?)/';

    private const string QUOTED_LITERAL = "/'(?:[^']|'')*'/";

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
        if (isset($this->connection)) {
            $this->connection->close();
        }
        parent::tearDown();
    }

    #[Test]
    public function theEntryPointsAreTheHoldersOfTheKeysetPaginator(): void
    {
        $this->assertSame(
            ConstructorDependents::of(KeysetPaginator::class),
            self::sorted(self::ENTRY_POINTS),
            'ENTRY_POINTS must name exactly the classes under api/src whose constructor takes the keyset paginator.',
        );
    }

    #[Test]
    public function theRepositoriesAreTheHoldersOfAnEntryPoint(): void
    {
        $holders = [];

        foreach (self::ENTRY_POINTS as $entryPoint) {
            $holders = [...$holders, ...ConstructorDependents::of($entryPoint)];
        }

        $this->assertSame(
            self::sorted($holders),
            self::sorted(self::REPOSITORIES),
            'REPOSITORIES must name exactly the classes under api/src whose constructor takes a keyset entry point.',
        );
    }

    /**
     * @param class-string $repository
     */
    #[Test]
    #[DataProvider('provideTheSealedBaseQueryIsTheSameTextForEveryRequestCases')]
    public function theSealedBaseQueryIsTheSameTextForEveryRequest(string $repository): void
    {
        $subject = $this->build($repository);
        $search = $this->searchMethodOf($subject);
        $texts = [];

        foreach (FieldMapDerivedRequests::for($subject) as $label => $criteria) {
            try {
                $search->invokeArgs($subject, $this->argumentsFor($search, $criteria));
                $this->assertNull($criteria->cursor, \sprintf('The "%s" request must reject its cursor.', $label));
            } catch (InvalidCursor) {
                $this->assertNotNull($criteria->cursor, \sprintf('The "%s" request carries no cursor.', $label));
            }

            $read = \array_filter($this->reads->take(), \is_string(...));
            $this->assertNotEmpty($read, \sprintf('The "%s" request read no query text.', $label));

            foreach ($read as $text) {
                $this->assertDoesNotMatchRegularExpression(
                    self::POSITIONAL_PLACEHOLDER,
                    (string) \preg_replace(self::QUOTED_LITERAL, "''", $text),
                    \sprintf('%s binds a base query by position; a base query binds by name.', $repository),
                );
            }

            $texts[$label] = \implode("\n", $read);
        }

        $this->assertGreaterThan(
            \count(FieldMapDerivedRequests::askingNothingOfAFieldMap()),
            \count($texts),
            'The field maps must have yielded requests of their own.',
        );
        $this->assertCount(
            1,
            \array_unique($texts),
            \sprintf(
                '%s authors a base query that moves with the request, so a cursor it mints is rejected on the '
                . "follow-up. Texts read, by request:\n%s",
                $repository,
                \var_export(\array_map(\array_keys(...), self::groupedByText($texts)), true),
            ),
        );
    }

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function provideTheSealedBaseQueryIsTheSameTextForEveryRequestCases(): iterable
    {
        foreach (self::REPOSITORIES as $repository) {
            yield $repository => [$repository];
        }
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

    /**
     * @param array<string, string> $texts
     *
     * @return array<string, array<string, true>> request labels, grouped by the text they read
     */
    private static function groupedByText(array $texts): array
    {
        $groups = [];

        foreach ($texts as $label => $text) {
            $groups[$text][$label] = true;
        }

        return $groups;
    }

    /**
     * @param list<class-string> $classes
     *
     * @return list<class-string>
     */
    private static function sorted(array $classes): array
    {
        \sort($classes);

        return $classes;
    }
}

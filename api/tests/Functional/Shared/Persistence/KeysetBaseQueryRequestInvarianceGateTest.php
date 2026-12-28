<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Persistence;

use Doctrine\DBAL\Connection;
use Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal\AuditTimelineKeysetPaginator;
use Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal\DbalAuditTimelineRepository;
use Erpify\Backoffice\Bank\Infrastructure\Persistence\Doctrine\DoctrineBankRepository;
use Erpify\Backoffice\BankAccount\Infrastructure\Persistence\Doctrine\DoctrineBankAccountCollectionSearchRepository;
use Erpify\Backoffice\BankAccount\Infrastructure\Persistence\Doctrine\DoctrineBankAccountSearchRepository;
use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\DoctrineDocumentListingRepository;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DoctrineUserSearchRepository;
use Erpify\Organization\Membership\Infrastructure\Persistence\Doctrine\DoctrineOrganizationMemberSearchRepository;
use Erpify\Shared\Search\Domain\Exception\InvalidCursor;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\DoctrineSearchEngine;
use Erpify\Shared\Search\Infrastructure\Persistence\Keyset\KeysetPaginator;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Functional\Shared\Persistence\Fixtures\FieldMapDerivedRequests;
use Erpify\Tests\Functional\Shared\Persistence\Fixtures\KeysetHolders;
use Erpify\Tests\Functional\Shared\Persistence\Fixtures\KeysetRepositoryHarness;
use Erpify\Tests\Functional\Shared\Persistence\Fixtures\QueryTextReads;
use Erpify\Tests\Functional\Shared\Persistence\Fixtures\ReadRecordingConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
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
    use SeatsAnOrganization;

    /** @var list<class-string> the services that seal a base query's text into a cursor fingerprint */
    private const array ENTRY_POINTS = [AuditTimelineKeysetPaginator::class, DoctrineSearchEngine::class];

    /** @var list<class-string> the one list a new keyset repository is added to */
    public const array REPOSITORIES = [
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

    private KeysetRepositoryHarness $harness;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->enterOrganization();

        $this->reads = new QueryTextReads();
        $this->connection = ReadRecordingConnection::like($this->service(Connection::class), $this->reads);
        $this->harness = new KeysetRepositoryHarness(self::getContainer(), $this->reads, $this->connection);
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
            KeysetHolders::entryPoints(),
            self::sorted(self::ENTRY_POINTS),
            'ENTRY_POINTS must name exactly the classes under api/src whose constructor takes the keyset paginator.',
        );
    }

    #[Test]
    public function theRepositoriesAreTheHoldersOfAnEntryPoint(): void
    {
        $this->assertSame(
            KeysetHolders::repositories(),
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
        $subject = $this->harness->build($repository);
        $search = $this->harness->searchMethodOf($subject);
        $texts = [];

        foreach (FieldMapDerivedRequests::for($subject) as $label => $criteria) {
            try {
                $search->invokeArgs($subject, $this->harness->argumentsFor($search, $criteria));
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

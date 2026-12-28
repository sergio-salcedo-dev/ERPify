<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Shared\Search\Domain\Exception\InvalidCursor;
use Erpify\Shared\Search\Domain\Exception\InvalidCursorCause;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Erpify\Shared\Search\Domain\SortDirection;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\DoctrineSearchEngine;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\Keyset\CursorPositionExtractor;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\Keyset\OrderByColumns;
use Erpify\Shared\Search\Infrastructure\Persistence\Keyset\Cursor;
use Erpify\Shared\Search\Infrastructure\Persistence\Keyset\CursorCodec;
use Erpify\Shared\Search\Infrastructure\Persistence\Keyset\KeysetPaginator;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Functional\Shared\Persistence\Fixtures\FieldMapDerivedRequests;
use Erpify\Tests\Functional\Shared\Persistence\Fixtures\KeysetHolders;
use Erpify\Tests\Functional\Shared\Persistence\Fixtures\KeysetRepositoryHarness;
use Erpify\Tests\Functional\Shared\Persistence\Fixtures\QueryTextReads;
use Erpify\Tests\Functional\Shared\Persistence\Fixtures\ReadRecordingConnection;
use Erpify\Tests\Support\ConstructorDependents;
use Erpify\Tests\Unit\Shared\Search\Infrastructure\Persistence\Keyset\CursorTokenExposure;
use LengthException;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A keyset cursor travels in a query string, so whatever it carries reaches the per-error log line, the
 * router's own log line and both error trackers. It carries the boundary row's sort values and its id, and
 * several lists sort by a column that names a person. The codec therefore seals the position, and this holds
 * that for every list that paginates by keyset.
 *
 * What it asserts:
 *   - the codec has exactly the holders named here, so no class under `api/src` takes it to mint beside them;
 *   - the secret the container hands the codec is not empty;
 *   - for every repository holding a keyset entry point and every field its sort map exposes, a boundary row
 *     with a sentinel in each ordering column becomes a token that holds neither sentinel as written,
 *     percent-encoded, in hexadecimal or in base64 (at each of its three byte alignments), that is not base64
 *     of a JSON document, that a codec under another secret refuses as `signature`, and that differs from a
 *     second token minted for the same position;
 *   - every sortable column of character type declares a length, and the widest value it admits still fits
 *     the cursor cap, so a long row cannot turn a page into a server error.
 *
 * The repositories and their sortable fields are derived — {@see KeysetHolders},
 * {@see FieldMapDerivedRequests::sortPathsOf()} — so a list or a sortable column added later is covered from
 * the commit that adds it; the universe must equal
 * {@see KeysetBaseQueryRequestInvarianceGateTest::REPOSITORIES}, the one list a new repository is named in.
 *
 * What a green cannot see:
 *   - The per-repository half mints at the codec seam from a synthetic row; it seeds no store and drives no
 *     search. Every list's position goes through the Doctrine {@see CursorPositionExtractor} here, while the
 *     audit timeline reads its own in production (`AuditTimelineKeysetSource::position()`): for that list
 *     this proves the codec over its column names, not its extraction.
 *   - Only an ascending sort is driven; the direction changes no value a position holds.
 *   - A token built without the codec. The holder pin sees a constructor that takes the codec, not a class
 *     that encodes a position by hand.
 *   - Whether the cipher is sound. The spellings tried are the ones a reader could reverse without a key;
 *     `CursorCodecTest` and `CursorCodecRejectionTest` are the control on the codec itself.
 *   - Anything else a link carries: the filters and the sort of the request are the client's own and are
 *     redacted in the sinks, not sealed.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversNothing]
final class KeysetCursorConfidentialityGateTest extends KernelTestCase
{
    use SeatsAnOrganization;

    /** @var list<class-string> everything under `api/src` whose constructor takes the cursor codec */
    private const array CODEC_HOLDERS = [DoctrineSearchEngine::class, KeysetPaginator::class];

    private const string SORT_SENTINEL = 'sentinel.person+keyset@example.test';

    private const string ID_SENTINEL = '0190a0e0-5e47-7c1d-8e11-5e4711e15e47';

    private const string FINGERPRINT = '0123456789abcdef0123456789abcdef';

    private const array CHARACTER_TYPES = ['character varying', 'character', 'text'];

    /** The root of a base query: DQL names an entity class, SQL a table; both are followed by the alias. */
    private const string QUERY_ROOT = '/\bFROM\s+([\w\\\]+)\s+(?:AS\s+)?(\w+)/i';

    private QueryTextReads $reads;

    private ReadRecordingConnection $connection;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->enterOrganization();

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
    public function theCodecHasExactlyTheHoldersNamedHere(): void
    {
        $this->assertSame(
            self::CODEC_HOLDERS,
            ConstructorDependents::of(CursorCodec::class),
            'CODEC_HOLDERS must name exactly the classes under api/src whose constructor takes the cursor codec.',
        );
    }

    #[Test]
    public function theUniverseIsTheRepositoriesNamedHere(): void
    {
        $named = KeysetBaseQueryRequestInvarianceGateTest::REPOSITORIES;
        \sort($named);

        $this->assertSame(
            $named,
            KeysetHolders::repositories(),
            'The repositories named by the invariance gate are not the holders of a keyset entry point.',
        );
    }

    #[Test]
    public function theContainerHandsTheCodecASecret(): void
    {
        $secret = self::getContainer()->getParameter('kernel.secret');

        $this->assertIsString($secret);
        $this->assertNotSame('', $secret, 'kernel.secret is empty: every HMAC and key derived from it is public.');
    }

    /**
     * @param class-string $repository
     */
    #[Test]
    #[DataProvider('provideEveryKeysetRepositoryCases')]
    public function noSortableFieldSurvivesInACursor(string $repository): void
    {
        $extractor = $this->service(CursorPositionExtractor::class);
        $codec = $this->service(CursorCodec::class);
        $foreign = new CursorCodec('a-secret-this-deployment-does-not-hold');

        foreach ($this->sortPathsOf($repository) as $field => $path) {
            $subject = \sprintf('%s sorted by "%s"', $repository, $field);
            $columns = OrderByColumns::fromPrimarySort($path, SortDirection::ASC);
            $position = $extractor->extract($columns, $this->boundaryRow($columns));

            $this->assertSame(
                [self::SORT_SENTINEL, self::ID_SENTINEL],
                \array_values($position),
                \sprintf('%s must read both sentinels into its position.', $subject),
            );

            foreach ([Cursor::DIRECTION_AFTER, Cursor::DIRECTION_BEFORE] as $direction) {
                $cursor = new Cursor(CursorCodec::CURRENT_VERSION, $direction, $position, self::FINGERPRINT);
                $token = $codec->encode($cursor);

                $this->assertKeepsItsPosition($token, $subject);
                $this->assertNotSame($token, $codec->encode($cursor), $subject . ' mints one token a position.');
                $this->assertSame($position, $codec->decode($token, self::FINGERPRINT, $direction)->values);
                $this->assertOpensUnderNoOtherSecret($foreign, $token, $direction, $subject);
            }
        }
    }

    /**
     * @param class-string $repository
     */
    #[Test]
    #[DataProvider('provideEveryKeysetRepositoryCases')]
    public function everySortableColumnFitsTheCursor(string $repository): void
    {
        $codec = $this->service(CursorCodec::class);
        [$table, $alias, $columnOf] = $this->rootOf($repository);

        foreach ($this->sortPathsOf($repository) as $field => $path) {
            $subject = \sprintf('%s sorted by "%s" (%s)', $repository, $field, $path);
            $parts = \explode('.', $path, 2);
            $this->assertSame($alias, $parts[0], $subject . ' sorts by a column off the root of its base query.');
            $this->assertArrayHasKey(1, $parts, $subject . ' must qualify its sort path with the root alias.');

            $column = $this->service(Connection::class)->fetchAssociative(
                'SELECT data_type, character_maximum_length FROM information_schema.columns '
                . 'WHERE table_schema = current_schema() AND table_name = :table AND column_name = :column',
                ['table' => $table, 'column' => $columnOf($parts[1])],
            );
            $this->assertIsArray($column, $subject . ' names a column the schema does not hold.');

            if (!\in_array($column['data_type'] ?? null, self::CHARACTER_TYPES, true)) {
                continue;
            }

            $length = $column['character_maximum_length'] ?? null;
            $this->assertIsInt(
                $length,
                $subject . ' sorts by a character column with no declared length: one long row would be a '
                . 'position no cursor can carry.',
            );

            try {
                // A control character is the widest a character gets in the sealed body: six bytes of JSON.
                $widest = [
                    $path => \str_repeat("\x01", $length),
                    OrderByColumns::TIE_BREAK_COLUMN => self::ID_SENTINEL,
                ];
                $codec->encode(
                    new Cursor(CursorCodec::CURRENT_VERSION, Cursor::DIRECTION_BEFORE, $widest, self::FINGERPRINT),
                );
            } catch (LengthException $lengthException) {
                $this->fail(\sprintf(
                    '%s admits %d characters, which is more than a cursor carries: %s',
                    $subject,
                    $length,
                    $lengthException->getMessage(),
                ));
            }
        }
    }

    /**
     * @return iterable<class-string, array{class-string}>
     */
    public static function provideEveryKeysetRepositoryCases(): iterable
    {
        foreach (KeysetBaseQueryRequestInvarianceGateTest::REPOSITORIES as $repository) {
            yield $repository => [$repository];
        }
    }

    /**
     * @param class-string $repository
     *
     * @return non-empty-array<string, string>
     */
    private function sortPathsOf(string $repository): array
    {
        // The sort map is built by a method that reads nothing off the instance, so no collaborator is wired.
        return FieldMapDerivedRequests::sortPathsOf(
            (new ReflectionClass($repository))->newInstanceWithoutConstructor(),
        );
    }

    /**
     * The table a repository's base query reads, the alias it gives it and how a sort path's field maps to a
     * column there — read off the base query the repository itself authors for a bare request.
     *
     * @param class-string $repository
     *
     * @return array{string, string, callable(string): string}
     */
    private function rootOf(string $repository): array
    {
        $harness = new KeysetRepositoryHarness(self::getContainer(), $this->reads, $this->connection);
        $subject = $harness->build($repository);
        $search = $harness->searchMethodOf($subject);
        $search->invokeArgs($subject, $harness->argumentsFor($search, new SearchCriteria()));

        $texts = \array_values(\array_filter($this->reads->take(), \is_string(...)));
        $this->assertNotEmpty($texts, \sprintf('%s read no base query.', $repository));
        $this->assertSame(1, \preg_match(self::QUERY_ROOT, $texts[0], $root), $repository . ' has no readable FROM.');

        if (!\class_exists($root[1])) {
            return [$root[1], $root[2], static fn (string $field): string => $field];
        }

        $metadata = $this->service(EntityManagerInterface::class)->getClassMetadata($root[1]);

        return [$metadata->getTableName(), $root[2], $metadata->getColumnName(...)];
    }

    /**
     * A row holding one sentinel in the sort column and another in the tie-break, keyed the way the
     * extractor reads an array row.
     *
     * @return array<string, string>
     */
    private function boundaryRow(OrderByColumns $columns): array
    {
        $row = [];

        foreach ($columns->columnNames() as $column) {
            $parts = \explode('.', $column, 2);
            $row[$parts[1] ?? $parts[0]] = $columns->tieBreakColumn() === $column
                ? self::ID_SENTINEL
                : self::SORT_SENTINEL;
        }

        return $row;
    }

    private function assertKeepsItsPosition(string $token, string $subject): void
    {
        foreach ([self::SORT_SENTINEL, self::ID_SENTINEL] as $sentinel) {
            foreach (CursorTokenExposure::spellingsOf($sentinel) as $spelling) {
                $this->assertStringNotContainsString(
                    $spelling,
                    $token,
                    \sprintf('The cursor of %s exposes a boundary value to any reader of the URL.', $subject),
                );
            }
        }

        $this->assertFalse(
            CursorTokenExposure::readsAsAPosition($token),
            \sprintf('The cursor of %s opens without the key.', $subject),
        );
    }

    private function assertOpensUnderNoOtherSecret(
        CursorCodec $foreign,
        string $token,
        string $direction,
        string $subject,
    ): void {
        try {
            $foreign->decode($token, self::FINGERPRINT, $direction);
            $this->fail(\sprintf('The cursor of %s opens under a secret this deployment does not hold.', $subject));
        } catch (InvalidCursor $invalidCursor) {
            $this->assertSame(InvalidCursorCause::Signature, $invalidCursor->cause);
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
}

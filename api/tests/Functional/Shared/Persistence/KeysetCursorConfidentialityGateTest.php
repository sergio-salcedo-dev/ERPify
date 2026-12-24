<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Persistence;

use Erpify\Shared\Search\Domain\SortDirection;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\DoctrineSearchEngine;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\Keyset\CursorPositionExtractor;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\Keyset\OrderByColumns;
use Erpify\Shared\Search\Infrastructure\Persistence\Keyset\Cursor;
use Erpify\Shared\Search\Infrastructure\Persistence\Keyset\CursorCodec;
use Erpify\Shared\Search\Infrastructure\Persistence\Keyset\KeysetPaginator;
use Erpify\Tests\Functional\Shared\Persistence\Fixtures\FieldMapDerivedRequests;
use Erpify\Tests\Functional\Shared\Persistence\Fixtures\KeysetHolders;
use Erpify\Tests\Support\ConstructorDependents;
use Erpify\Tests\Unit\Shared\Search\Infrastructure\Persistence\Keyset\CursorTokenExposure;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A keyset cursor travels in a query string, so whatever it carries is published to every reader of a URL:
 * browser history, the per-error log line, an error tracker. It carries the boundary row's sort values and
 * its id, and several lists sort by a column that names a person. The codec therefore seals the position,
 * and this holds that for every list that paginates by keyset.
 *
 * Two halves. Structurally, the codec has exactly the holders named here, so no class mints a token of its
 * own beside it. Then, for every repository holding a keyset entry point and every field its sort map
 * exposes, a boundary row with a sentinel in each ordering column is turned into a cursor by the container's
 * own extractor and codec, and neither sentinel survives in the token under any reversible spelling, nor is
 * the token an encoded document a reader could open.
 *
 * The repositories and their sortable fields are derived — {@see KeysetHolders},
 * {@see FieldMapDerivedRequests::sortPathsOf()} — so a list or a sortable column added later is covered from
 * the commit that adds it; {@see KeysetBaseQueryRequestInvarianceGateTest} pins that universe by name.
 *
 * @internal
 */
#[CoversNothing]
final class KeysetCursorConfidentialityGateTest extends KernelTestCase
{
    /** @var list<class-string> everything under `api/src` that can seal or open a cursor */
    private const array CODEC_HOLDERS = [DoctrineSearchEngine::class, KeysetPaginator::class];

    private const string SORT_SENTINEL = 'sentinel.person+keyset@example.test';

    private const string ID_SENTINEL = '0190a0e0-5e47-7c1d-8e11-5e4711e15e47';

    private const string FINGERPRINT = '0123456789abcdef0123456789abcdef';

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
    public function theUniverseHoldsEveryKeysetRepository(): void
    {
        $this->assertSame(
            KeysetHolders::repositories(),
            \array_keys(\iterator_to_array(self::provideNoSortableFieldSurvivesInACursorCases())),
        );
    }

    /**
     * @param class-string $repository
     */
    #[Test]
    #[DataProvider('provideNoSortableFieldSurvivesInACursorCases')]
    public function noSortableFieldSurvivesInACursor(string $repository): void
    {
        $extractor = self::getContainer()->get(CursorPositionExtractor::class);
        $codec = self::getContainer()->get(CursorCodec::class);
        $this->assertInstanceOf(CursorPositionExtractor::class, $extractor);
        $this->assertInstanceOf(CursorCodec::class, $codec);

        // The sort map is built by a method that reads nothing off the instance, so no collaborator is wired.
        $paths = FieldMapDerivedRequests::sortPathsOf(
            (new ReflectionClass($repository))->newInstanceWithoutConstructor(),
        );

        foreach ($paths as $field => $path) {
            $columns = OrderByColumns::fromPrimarySort($path, SortDirection::ASC);
            $position = $extractor->extract($columns, $this->boundaryRow($columns));

            $this->assertSame(
                [self::SORT_SENTINEL, self::ID_SENTINEL],
                \array_values($position),
                \sprintf('%s sorted by "%s" must read both sentinels into its position.', $repository, $field),
            );

            foreach ([Cursor::DIRECTION_AFTER, Cursor::DIRECTION_BEFORE] as $direction) {
                $token = $codec->encode(
                    new Cursor(CursorCodec::CURRENT_VERSION, $direction, $position, self::FINGERPRINT),
                );

                $this->assertKeepsItsPosition($token, \sprintf('%s sorted by "%s"', $repository, $field));
                $this->assertSame($position, $codec->decode($token, self::FINGERPRINT, $direction)->values);
            }
        }
    }

    /**
     * @return iterable<class-string, array{class-string}>
     */
    public static function provideNoSortableFieldSurvivesInACursorCases(): iterable
    {
        foreach (KeysetHolders::repositories() as $repository) {
            yield $repository => [$repository];
        }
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
}

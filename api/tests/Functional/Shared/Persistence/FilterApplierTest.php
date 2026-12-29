<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Persistence;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Erpify\Backoffice\Bank\Domain\Entity\Bank;
use Erpify\Shared\Search\Domain\Exception\InvalidSearchValue;
use Erpify\Shared\Search\Domain\Exception\UnknownSearchField;
use Erpify\Shared\Search\Domain\Exception\UnsupportedSearchOperator;
use Erpify\Shared\Search\Domain\Filter;
use Erpify\Shared\Search\Domain\FilterOperator;
use Erpify\Shared\Search\Domain\Filters;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\FieldMapping;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\FilterApplier;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\Keyset\AppliedFilters;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\NormalizedTextFieldNormalizer;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\SearchFieldMap;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\SeatsAnOrganization;
use InvalidArgumentException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Integration lock for the filter applier against real Postgres (never SQLite): values are
 * always bound (never interpolated into DQL), the field's normalizer applies to every
 * operator, CONTAINS escapes LIKE wildcards, and the mandatory `SearchFieldMap` allow-list
 * rejects unmapped fields and disallowed operators.
 *
 * Tests that persist rows run inside {@see inRolledBackTransaction} — the suite has no DAMA
 * auto-rollback and shares the dev database connection, so rows carry per-test unique
 * suffixes and assertions never count whole tables.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.TooManyPublicMethods")
 */
#[CoversClass(FilterApplier::class)]
#[CoversClass(SearchFieldMap::class)]
#[CoversClass(FieldMapping::class)]
#[CoversClass(NormalizedTextFieldNormalizer::class)]
#[CoversClass(AppliedFilters::class)]
final class FilterApplierTest extends KernelTestCase
{
    use SeatsAnOrganization;

    private EntityManagerInterface $entityManager;

    private FilterApplier $filterApplier;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);

        $this->entityManager = $entityManager;
        $this->filterApplier = new FilterApplier();
    }

    public function testEqWithNormalizerMatchesCaseAndDiacriticInsensitively(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $suffix = $this->uniqueSuffix();
            $bank = $this->createBank('Bánçó Ñandú ' . $suffix, 'BNE' . $suffix);

            $queryBuilder = $this->bankQueryBuilder();
            $this->filterApplier->apply(
                $queryBuilder,
                Filters::fromList([Filter::eq('name', '  BÁNÇÓ ñandú ' . $suffix . '  ')]),
                $this->bankFieldMap(),
            );

            $this->assertSame([$bank->getId()], $this->resultIds($queryBuilder));
        });
    }

    public function testInWithNormalizerAppliesNormalizationToEachItem(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $suffixOne = $this->uniqueSuffix();
            $suffixTwo = $this->uniqueSuffix();
            $suffixThree = $this->uniqueSuffix();
            $bankOne = $this->createBank('Bánçó Úno ' . $suffixOne, 'BNI' . $suffixOne);
            $bankTwo = $this->createBank('Banco Dos ' . $suffixTwo, 'BNI' . $suffixTwo);
            $this->createBank('Banco Tres ' . $suffixThree, 'BNI' . $suffixThree);

            $queryBuilder = $this->bankQueryBuilder();
            $this->filterApplier->apply(
                $queryBuilder,
                Filters::fromList([
                    Filter::in('name', ['BÁNÇÓ ÚNO ' . $suffixOne, 'banco dos ' . $suffixTwo]),
                ]),
                $this->bankFieldMap(),
            );

            $this->assertEqualsCanonicalizing(
                [$bankOne->getId(), $bankTwo->getId()],
                $this->resultIds($queryBuilder),
            );
        });
    }

    public function testContainsWithNormalizerFindsDiacriticTerm(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $suffix = $this->uniqueSuffix();
            $bank = $this->createBank('Bánçó Ñandú ' . $suffix, 'BNC' . $suffix);

            $queryBuilder = $this->bankQueryBuilder();
            $this->filterApplier->apply(
                $queryBuilder,
                Filters::fromList([Filter::contains('name', 'ÑANDÚ ' . $suffix)]),
                $this->bankFieldMap(),
            );

            $this->assertSame([$bank->getId()], $this->resultIds($queryBuilder));
        });
    }

    public function testContainsWithoutNormalizerFallsBackToCaseInsensitiveLike(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $suffix = $this->uniqueSuffix();
            $bank = $this->createBank('Banco Fallback ' . $suffix, 'BNF' . $suffix);

            $queryBuilder = $this->bankQueryBuilder();
            $this->filterApplier->apply(
                $queryBuilder,
                Filters::fromList([Filter::contains('shortName', 'bnf' . \strtolower($suffix))]),
                $this->bankFieldMap(),
            );

            $this->assertSame([$bank->getId()], $this->resultIds($queryBuilder));
        });
    }

    #[DataProvider('provideContainsEscapesLikeWildcardCases')]
    public function testContainsEscapesLikeWildcard(
        string $literalName,
        string $decoyName,
        string $shortNamePrefix,
        string $containsTerm,
    ): void {
        $this->inRolledBackTransaction(function () use (
            $literalName,
            $decoyName,
            $shortNamePrefix,
            $containsTerm,
        ): void {
            $suffixLiteral = $this->uniqueSuffix();
            $suffixDecoy = $this->uniqueSuffix();
            $literal = $this->createBank($literalName . ' ' . $suffixLiteral, $shortNamePrefix . $suffixLiteral);
            $decoy = $this->createBank($decoyName . ' ' . $suffixDecoy, $shortNamePrefix . $suffixDecoy);

            $queryBuilder = $this->bankQueryBuilder();
            $this->filterApplier->apply(
                $queryBuilder,
                Filters::fromList([Filter::contains('name', $containsTerm)]),
                $this->bankFieldMap(),
            );

            $resultIds = $this->resultIds($queryBuilder);
            $this->assertContains($literal->getId(), $resultIds);
            $this->assertNotContains($decoy->getId(), $resultIds);
        });
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function provideContainsEscapesLikeWildcardCases(): iterable
    {
        // Unescaped '\b' in a LIKE pattern means literal 'b', so broken escaping would
        // match 'ab' while missing the row that actually contains 'a\b'.
        yield 'percent wildcard' => ['Banco 100% Legal', 'Banco 100x Legal', 'BNP', '100% Legal'];
        yield 'underscore wildcard' => ['Plan a_b', 'Plan axb', 'BNL', 'a_b'];
        yield 'backslash escape' => ['Ruta a\b', 'Ruta ab', 'BNB', 'a\b'];
    }

    public function testSameFieldFiltersComposeWithAnd(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $token = \strtolower($this->uniqueSuffix());
            $match = $this->createBank('Alfa ' . $token . ' Norte', 'BNA' . $this->uniqueSuffix());
            $this->createBank('Alfa ' . $token . ' Sur', 'BNA' . $this->uniqueSuffix());
            $this->createBank('Beta ' . $token . ' Norte', 'BNA' . $this->uniqueSuffix());

            $queryBuilder = $this->bankQueryBuilder();
            $this->filterApplier->apply(
                $queryBuilder,
                Filters::fromList([
                    Filter::contains('name', 'alfa ' . $token),
                    Filter::contains('name', 'norte'),
                ]),
                $this->bankFieldMap(),
            );

            $this->assertSame([$match->getId()], $this->resultIds($queryBuilder));
        });
    }

    public function testValuesAreBoundNeverInterpolated(): void
    {
        $queryBuilder = $this->bankQueryBuilder();
        $this->filterApplier->apply(
            $queryBuilder,
            Filters::fromList([
                Filter::eq('name', 'Bánçó Ñandú'),
                Filter::contains('name', 'ñandú'),
            ]),
            $this->bankFieldMap(),
        );

        $dql = $queryBuilder->getDQL();
        $this->assertStringNotContainsString('nandu', $dql);
        $this->assertStringNotContainsString('Ñandú', $dql);
        $this->assertCount(2, $queryBuilder->getParameters());

        foreach ($queryBuilder->getParameters() as $parameter) {
            $this->assertStringStartsWith('p', $parameter->getName());
            $this->assertStringContainsString(':' . $parameter->getName(), $dql);
        }
    }

    public function testEmptyFiltersIsASilentNoOp(): void
    {
        $queryBuilder = $this->bankQueryBuilder();
        $dqlBefore = $queryBuilder->getDQL();

        $receipt = $this->filterApplier->apply($queryBuilder, Filters::none(), $this->bankFieldMap());

        $this->assertSame($dqlBefore, $queryBuilder->getDQL());
        $this->assertCount(0, $queryBuilder->getParameters());
        // The receipt of an empty input is the empty receipt — the trace's filters segment is blank.
        $this->assertSame([], $receipt->all());
    }

    public function testReturnsTheReceiptOfTheFiltersActuallyApplied(): void
    {
        $queryBuilder = $this->bankQueryBuilder();
        $name = Filter::eq('name', 'BBVA');
        $shortName = Filter::contains('shortName', 'BB');

        $receipt = $this->filterApplier->apply(
            $queryBuilder,
            Filters::fromList([$name, $shortName]),
            $this->bankFieldMap(),
        );

        // The receipt is the post-allow-list truth that feeds the trace/fingerprint (AR22): every
        // passing filter, preserving the domain objects — not the raw request, not a dropped subset.
        $this->assertSame([$name, $shortName], $receipt->all());
        $this->assertCount(2, $queryBuilder->getParameters());
    }

    public function testFieldOutsideTheAllowListIsRejected(): void
    {
        $this->expectException(UnknownSearchField::class);

        $this->filterApplier->apply(
            $this->bankQueryBuilder(),
            Filters::fromList([Filter::eq('secretColumn', 'x')]),
            $this->bankFieldMap(),
        );
    }

    public function testOperatorNotAllowedForTheFieldIsRejected(): void
    {
        $this->expectException(UnsupportedSearchOperator::class);

        $this->filterApplier->apply(
            $this->bankQueryBuilder(),
            Filters::fromList([Filter::contains('id', 'abc')]),
            $this->bankFieldMap(),
        );
    }

    public function testMalformedUuidOnUuidRequiringFieldIsRejected(): void
    {
        try {
            $this->filterApplier->apply(
                $this->bankQueryBuilder(),
                Filters::fromList([Filter::eq('id', 'not-a-uuid')]),
                $this->bankFieldMap(),
            );

            $this->fail('Expected InvalidSearchValue to be thrown.');
        } catch (InvalidSearchValue $invalidSearchValue) {
            // Context carries the public field and the 0-based offending position — never the value.
            $this->assertSame(['field' => 'id', 'position' => 0], $invalidSearchValue->context());
        }
    }

    public function testMalformedUuidInListOnUuidRequiringFieldIsRejectedWithItsPosition(): void
    {
        try {
            $this->filterApplier->apply(
                $this->bankQueryBuilder(),
                Filters::fromList([Filter::in('id', [Uuid::generate(), 'not-a-uuid'])]),
                $this->bankFieldMap(),
            );

            $this->fail('Expected InvalidSearchValue to be thrown.');
        } catch (InvalidSearchValue $invalidSearchValue) {
            $this->assertSame(['field' => 'id', 'position' => 1], $invalidSearchValue->context());
        }
    }

    public function testValidUuidOnUuidRequiringFieldIsBoundWithoutError(): void
    {
        $queryBuilder = $this->bankQueryBuilder();

        $this->filterApplier->apply(
            $queryBuilder,
            Filters::fromList([Filter::eq('id', Uuid::generate())]),
            $this->bankFieldMap(),
        );

        $this->assertCount(1, $queryBuilder->getParameters());
    }

    /**
     * "ㅇ" (U+3147) passes every Unicode-aware blank check and folds to "" under the ICU rule, so a caller can
     * send it: it is client input and must be the blank-value 422, never an exception the pipeline turns 500.
     */
    public function testAValueThatFoldsToBlankIsRejectedAsABlankSearchValue(): void
    {
        try {
            $this->filterApplier->apply(
                $this->bankQueryBuilder(),
                Filters::fromList([Filter::contains('name', 'ㅇ')]),
                $this->bankFieldMap(),
            );
            $this->fail('Expected InvalidSearchValue to be thrown.');
        } catch (InvalidSearchValue $invalidSearchValue) {
            $this->assertSame(['field' => 'name', 'position' => 0], $invalidSearchValue->context());
        }
    }

    public function testAListItemThatFoldsToBlankIsRejectedWithItsPosition(): void
    {
        try {
            $this->filterApplier->apply(
                $this->bankQueryBuilder(),
                Filters::fromList([Filter::in('name', ['Société Générale', 'ㅇ'])]),
                $this->bankFieldMap(),
            );
            $this->fail('Expected InvalidSearchValue to be thrown.');
        } catch (InvalidSearchValue $invalidSearchValue) {
            $this->assertSame(['field' => 'name', 'position' => 1], $invalidSearchValue->context());
        }
    }

    public function testEmptyInListIsRejectedAsProgrammerError(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->filterApplier->apply(
            $this->bankQueryBuilder(),
            Filters::fromList([Filter::in('name', [])]),
            $this->bankFieldMap(),
        );
    }

    /**
     * Runs the test body inside a transaction that is always rolled back, so persisted rows
     * never leak into the shared dev database. Deliberately not a tearDown() override —
     * rector strips #[Override] from hooks with parent calls; a helper avoids
     * the override entirely.
     *
     * @param callable(): void $testBody
     */
    private function inRolledBackTransaction(callable $testBody): void
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $testBody();
        } finally {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
        }
    }

    private function bankFieldMap(): SearchFieldMap
    {
        return new SearchFieldMap([
            // `In` is named here and not inherited: it is absent from the default operator set, and the
            // subject of these cases is what `FilterApplier` DOES with a list — normalising each item,
            // refusing an empty one — not which fields production grants it to. A fixture that mirrored
            // the repository would leave those two behaviours unexercised.
            'name' => new FieldMapping(
                'b.nameNormalized',
                new NormalizedTextFieldNormalizer(),
                operators: [FilterOperator::Eq, FilterOperator::In, FilterOperator::Contains],
            ),
            'shortName' => new FieldMapping('b.shortName'),
            'id' => new FieldMapping(
                'b.id',
                operators: [FilterOperator::Eq, FilterOperator::In],
                requiresUuidValues: true,
            ),
        ]);
    }

    private function bankQueryBuilder(): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()->select('b')->from(Bank::class, 'b');
    }

    private function createBank(string $name, string $shortName): Bank
    {
        $bank = Bank::create(Uuid::generate(), $this->enterOrganization(), $name, $shortName);
        $this->entityManager->persist($bank);
        $this->entityManager->flush();

        return $bank;
    }

    /**
     * @return list<string|null>
     */
    private function resultIds(QueryBuilder $queryBuilder): array
    {
        /** @var list<Bank> $banks */
        $banks = $queryBuilder->getQuery()->getResult();

        return \array_map(static fn (Bank $bank): ?string => $bank->getId(), $banks);
    }

    private function uniqueSuffix(): string
    {
        // Last 8 hex chars: UUID v7 is time-ordered, so the FIRST chars are a timestamp prefix
        // shared by ids minted in the same run — only the tail is random enough per row.
        return \strtoupper(\substr(\str_replace('-', '', Uuid::generate()), -8));
    }
}

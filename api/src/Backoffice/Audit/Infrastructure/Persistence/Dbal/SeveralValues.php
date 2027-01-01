<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;

/**
 * Several values of one column, of which a page wants the rows of any.
 *
 * An index on `(organization_id, <column>, occurred_on, id)` holds the rows of one value in the order of the page, and
 * those of several values in no order at all. Asked for `<column> IN (…)`, PostgreSQL therefore walks the timeline
 * until it has a page of them, and expects that to be soon when other organizations have many: 332 ms over an
 * organization of 1.4 million rows that had few. So each value is read by itself, no further than a page, and the page
 * is the first of what they give together. Every value takes one descent of the index, whether it has rows or not.
 */
final readonly class SeveralValues
{
    /** As many as the wire admits in one filter. */
    public const int MAX = 100;

    private const string PARAMETER = 'several_values';

    /**
     * @param string       $column the column, qualified as the query names it
     * @param list<string> $values each of them once
     */
    public function __construct(private string $column, private array $values)
    {
    }

    /**
     * @param QueryBuilder $page  the page of the rows of any value, ordered and limited; never mutated
     * @param int          $limit the limit it carries
     * @param string       $order the order it carries, by the names its columns have in the result
     *
     * @return list<array<string, scalar|null>>
     */
    public function pageOf(Connection $connection, QueryBuilder $page, string $order, int $limit): array
    {
        $ofOneValue = (clone $page)->andWhere($this->column . ' = several.value');

        /** @var list<array<string, scalar|null>> */
        return $connection->executeQuery(
            \sprintf(
                'SELECT found.* FROM unnest(CAST(ARRAY[:%s] AS TEXT[])) AS several (value) '
                . 'CROSS JOIN LATERAL (%s) AS found ORDER BY %s LIMIT %d',
                self::PARAMETER,
                $ofOneValue->getSQL(),
                $order,
                $limit,
            ),
            [...$ofOneValue->getParameters(), self::PARAMETER => $this->values],
            [...$ofOneValue->getParameterTypes(), self::PARAMETER => ArrayParameterType::STRING],
        )->fetchAllAssociative();
    }
}

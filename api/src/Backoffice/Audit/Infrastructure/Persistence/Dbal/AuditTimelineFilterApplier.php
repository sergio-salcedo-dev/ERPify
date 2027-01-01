<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Erpify\Shared\Search\Domain\Exception\InvalidSearchValue;
use Erpify\Shared\Search\Domain\Exception\UnknownSearchField;
use Erpify\Shared\Search\Domain\Exception\UnsupportedSearchOperator;
use Erpify\Shared\Search\Domain\Filter;
use Erpify\Shared\Search\Domain\FilterOperator;
use Erpify\Shared\Search\Domain\Filters;
use Erpify\Shared\Search\Domain\StrictRangeBound;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\FieldMapping;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\SearchFieldMap;
use Erpify\Shared\Uuid\Domain\Uuid;
use InvalidArgumentException;
use LogicException;

/**
 * Translates the generic {@see Filters} into DBAL `andWhere` conditions over the raw `audit_log`
 * table, governed by the repository's mandatory {@see SearchFieldMap} allow-list — the DBAL twin of
 * the ORM `FilterApplier`. The append-only audit table has no Doctrine entity, so this works the
 * physical columns directly: client input never reaches SQL except as a bound parameter, UUID
 * columns are pre-validated (a malformed id is a 422, not a Postgres 22P02 → 500), and datetime
 * range bounds are parsed strictly before binding as `CAST(:p AS TIMESTAMPTZ)`.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class AuditTimelineFilterApplier
{
    private const string ACTION = 'a.action';

    /** Each leads, after the organization, an index in the order of the timeline. */
    private const array READ_VALUE_BY_VALUE = [self::ACTION, 'a.level', 'a.actor_type', 'a.resource_type'];

    private const array RANGE = [FilterOperator::Gt, FilterOperator::Gte, FilterOperator::Lt, FilterOperator::Lte];

    public function __construct(private AuditActions $actions)
    {
    }

    /** Reads the snapshot's vocabulary, once for each fragment, because nothing changes in it. */
    public static function overSnapshotOf(Connection $connection): self
    {
        return new self(new RememberedAuditActions(new OrganizationActions($connection)));
    }

    /**
     * @return SeveralValues|null the one filter that was not applied, for the caller to read the page by
     */
    public function apply(
        QueryBuilder $queryBuilder,
        Filters $filters,
        SearchFieldMap $fieldMap,
        string $organizationId,
    ): ?SeveralValues {
        $index = 0;
        $several = null;
        $isOnlyOne = $this->isOnlyOneBesideDates($filters);

        foreach ($filters as $filter) {
            $mapping = $fieldMap->mappingFor($filter->field)
                ?? throw UnknownSearchField::named($filter->field);

            if (!$mapping->allows($filter->operator)) {
                throw UnsupportedSearchOperator::forField($filter->field, $filter->operator);
            }

            if ($mapping->requiresUuidValues) {
                $this->ensureUuidValues($filter);
            }

            $values = $this->listedValues($mapping, $filter, $organizationId);

            if ($isOnlyOne && null !== $values && $this->isReadValueByValue($mapping, $values)) {
                $several = new SeveralValues($mapping->dqlPath, $values);

                continue;
            }

            null === $values
                ? $this->applyFilter($queryBuilder, $mapping, $filter, 'f' . $index)
                : $this->anyOf($queryBuilder, $mapping, $values, 'f' . $index);
            ++$index;
        }

        return $several;
    }

    /**
     * Beside another condition, the values one by one can cost far more than they save: when it is the other that few
     * rows meet, each value is walked to its end. Over 1.4 million rows, twelve frequent actions of a rare level take
     * 0.2 ms by the level and 1,500 by the actions.
     */
    private function isOnlyOneBesideDates(Filters $filters): bool
    {
        $count = 0;

        foreach ($filters as $filter) {
            $count += \in_array($filter->operator, self::RANGE, true) ? 0 : 1;
        }

        return 1 === $count;
    }

    /**
     * @param list<string> $values
     */
    private function isReadValueByValue(FieldMapping $mapping, array $values): bool
    {
        return \in_array($mapping->dqlPath, self::READ_VALUE_BY_VALUE, true)
            && \count($values) > 1
            && \count($values) <= SeveralValues::MAX;
    }

    /**
     * @return list<string>|null the values the field may have, each once, or null when the filter does not list them
     */
    private function listedValues(FieldMapping $mapping, Filter $filter, string $organizationId): ?array
    {
        return match ($filter->operator) {
            FilterOperator::In => $this->in($filter),
            FilterOperator::Contains => $this->containing($mapping, $filter, $organizationId),
            default => null,
        };
    }

    private function applyFilter(
        QueryBuilder $queryBuilder,
        FieldMapping $mapping,
        Filter $filter,
        string $name,
    ): void {
        match ($filter->operator) {
            FilterOperator::Eq => $this->eq($queryBuilder, $mapping, $filter, $name),
            FilterOperator::Gt => $this->range($queryBuilder, $mapping, $filter, $name, '>'),
            FilterOperator::Gte => $this->range($queryBuilder, $mapping, $filter, $name, '>='),
            FilterOperator::Lt => $this->range($queryBuilder, $mapping, $filter, $name, '<'),
            FilterOperator::Lte => $this->range($queryBuilder, $mapping, $filter, $name, '<='),
            FilterOperator::In, FilterOperator::Contains => throw new LogicException('A list is applied by anyOf().'),
        };
    }

    private function eq(QueryBuilder $queryBuilder, FieldMapping $mapping, Filter $filter, string $name): void
    {
        // A UUID column compared against a text parameter has no Postgres operator: cast the bound
        // value (already format-validated by ensureUuidValues) so the comparison stays index-backed.
        $condition = $mapping->requiresUuidValues
            ? \sprintf('%s = CAST(:%s AS UUID)', $mapping->dqlPath, $name)
            : \sprintf('%s = :%s', $mapping->dqlPath, $name);

        $queryBuilder->andWhere($condition)->setParameter($name, $this->scalarValue($filter));
    }

    /**
     * @return list<string>
     */
    private function in(Filter $filter): array
    {
        if (!\is_array($filter->value) || [] === $filter->value) {
            // Unreachable from the wire (shape validation rejects empty lists): fail loudly.
            throw new InvalidArgumentException('IN filter requires a non-empty list of values.');
        }

        return \array_values(\array_unique($filter->value));
    }

    /**
     * The text is resolved to the names it matches, and the rows are read by equality with them
     * ({@see OrganizationActions}). Only the action has a vocabulary to resolve it in.
     *
     * @return list<string>
     */
    private function containing(FieldMapping $mapping, Filter $filter, string $organizationId): array
    {
        if (self::ACTION !== $mapping->dqlPath) {
            throw new InvalidArgumentException('CONTAINS is answered for the action only.');
        }

        return $this->actions->containing($organizationId, $this->scalarValue($filter));
    }

    /**
     * @param list<string> $values
     */
    private function anyOf(QueryBuilder $queryBuilder, FieldMapping $mapping, array $values, string $name): void
    {
        if ([] === $values) {
            $queryBuilder->andWhere('1 = 0');

            return;
        }

        $queryBuilder
            ->andWhere(\sprintf('%s IN (:%s)', $mapping->dqlPath, $name))
            ->setParameter($name, $values, ArrayParameterType::STRING)
        ;
    }

    private function range(
        QueryBuilder $queryBuilder,
        FieldMapping $mapping,
        Filter $filter,
        string $name,
        string $comparison,
    ): void {
        if (!$mapping->requiresDateTimeValues) {
            throw new InvalidArgumentException(
                \sprintf('%s filter requires a field declared with datetime values.', $filter->operator->name),
            );
        }

        $queryBuilder
            ->andWhere(\sprintf('%s %s CAST(:%s AS TIMESTAMPTZ)', $mapping->dqlPath, $comparison, $name))
            ->setParameter($name, $this->dateTimeBound($filter)->format('Y-m-d H:i:s.uP'))
        ;
    }

    private function ensureUuidValues(Filter $filter): void
    {
        $values = \is_array($filter->value) ? $filter->value : [$filter->value];

        foreach ($values as $position => $value) {
            if (!Uuid::isValid((string) $value)) {
                throw InvalidSearchValue::notAUuid($filter->field, (int) $position);
            }
        }
    }

    /**
     * Parses a range bound as a strict RFC 3339 / ISO-8601 datetime and normalizes it to UTC (the
     * timezone `occurred_on` is written in). Strict by a byte-identical round-trip:
     * `createFromFormat` tolerates non-canonical digit widths without a warning, so only a value that
     * re-renders to itself is accepted — trailing data, calendar rollover and defaulted fields all
     * shift the render away. A non-parseable value is client input → 422, never a Postgres 22007 → 500.
     */
    private function dateTimeBound(Filter $filter): DateTimeImmutable
    {
        return StrictRangeBound::parse($this->scalarValue($filter))
            ?? throw InvalidSearchValue::notADateTime($filter->field, 0);
    }

    private function scalarValue(Filter $filter): string
    {
        if (!\is_string($filter->value)) {
            throw new InvalidArgumentException(
                \sprintf('%s filter requires a scalar string value.', $filter->operator->name),
            );
        }

        return $filter->value;
    }
}

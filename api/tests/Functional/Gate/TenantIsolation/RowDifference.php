<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate\TenantIsolation;

use Generator;

/**
 * Everything held before one request and after it, and what the request did to the rows of each organization.
 *
 * @internal
 */
final readonly class RowDifference
{
    /**
     * @param list<string> $before `<table> <row as JSON>`
     * @param list<string> $after
     */
    public function __construct(private array $before, private array $after)
    {
    }

    /**
     * @param SeededOrganization|null $caller who sent the request
     * @param string                  $shared a value both organizations may hold by now. A new row carrying it is
     *                                        excused when it is filed under the caller; any other is judged by what
     *                                        else it says
     *
     * @return Generator<int, string> one line per row of the organization that changed
     */
    public function to(
        SeededOrganization $organization,
        ?SeededOrganization $caller = null,
        string $shared = '',
    ): Generator {
        foreach (\array_diff($this->before, $this->after) as $row) {
            if ($organization->holds($row)) {
                yield 'it changed or removed: ' . \substr($row, 0, 300);
            }
        }

        foreach (\array_diff($this->after, $this->before) as $row) {
            if ('' !== $shared && $caller instanceof SeededOrganization && $caller->id === self::filedUnder($row)) {
                continue;
            }

            if ($organization->holds('' === $shared ? $row : \str_ireplace($shared, '', $row))) {
                yield 'it wrote about them: ' . \substr($row, 0, 300);
            }
        }
    }

    /**
     * Every row that has a column for its organization is filed under the one that wrote it.
     *
     * @param string|null $unowned  the table where this request files a row no organization owns, and has to, once
     * @param string|null $openedIn the organization where this request opens a session of its caller
     *
     * @return Generator<int, string>
     */
    public function misfiledBy(
        SeededOrganization $caller,
        ?string $unowned = null,
        ?string $openedIn = null,
    ): Generator {
        $filedForNobody = 0;

        foreach (\array_diff($this->after, $this->before) as $row) {
            $organization = self::filedUnder($row);

            if ('' === $organization && null !== $unowned && \str_starts_with($row, $unowned . ' ')) {
                ++$filedForNobody;

                continue;
            }

            if (null !== $organization && !$this->mayBeFiledUnder($organization, $row, $caller, $openedIn)) {
                yield \sprintf('it filed a row under "%s", not its caller: %s', $organization, \substr($row, 0, 300));
            }
        }

        if (null !== $unowned && 1 !== $filedForNobody) {
            yield \sprintf('it filed %d rows of nobody in %s, and has to file one.', $filedForNobody, $unowned);
        }
    }

    public function wroteTo(string $table): bool
    {
        return \array_any(
            \array_diff($this->after, $this->before),
            static fn (string $row): bool => \str_starts_with($row, $table . ' '),
        );
    }

    /**
     * Whether what the request names was there to be compared: the row whose id it is, or one with that value.
     */
    public function hadRowOf(string $named, string $column = '\w+'): bool
    {
        $held = \sprintf('/"%s": "%s"/i', $column, \preg_quote($named, '/'));

        return \array_any(
            $this->before,
            static fn (string $row): bool => 1 === \preg_match($held, $row),
        );
    }

    private function mayBeFiledUnder(
        string $organization,
        string $row,
        SeededOrganization $caller,
        ?string $openedIn,
    ): bool {
        return $caller->id === $organization || ($openedIn === $organization && self::isOfASession($row));
    }

    private static function isOfASession(string $row): bool
    {
        return \str_starts_with($row, 'iam_session ') || \str_contains($row, '"aggregate_type": "Iam.Session"');
    }

    /**
     * @return string|null null from a table with no such column, and empty from a row that leaves it empty
     */
    private static function filedUnder(string $row): ?string
    {
        $columns = \json_decode(\substr($row, (int) \strpos($row, ' ') + 1), true);

        if (!\is_array($columns)) {
            return null;
        }

        // The log calls its own `tenant_id`, and an event about a person or the installation leaves it empty.
        if (\is_string($columns['tenant_id'] ?? null)) {
            return $columns['tenant_id'];
        }

        if (!\array_key_exists('organization_id', $columns)) {
            return null;
        }

        return \is_string($columns['organization_id']) ? $columns['organization_id'] : '';
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate\TenantIsolation;

use Erpify\Tests\Support\TenantRouteProbe;
use OutOfBoundsException;

/**
 * One organization of the harness: its administrator, and every value it holds under the name
 * `api/.tenant-isolation-policy` calls it by. Each value is unique to it, so finding one in an answer given to the
 * other organization is a leak.
 *
 * @internal
 */
final readonly class SeededOrganization
{
    /**
     * @param array<string, string> $values  by resource name
     * @param int                   $banks   how many it has, which no two organizations share
     * @param array<string, string> $unowned what belongs to no organization, and so is not to be shown to this one
     */
    public function __construct(
        public string $id,
        public string $administratorId,
        private array $values,
        public int $banks,
        private array $unowned = [],
    ) {
    }

    /**
     * The same organization, asked for by another of its administrators.
     */
    public function askedBy(string $resource): self
    {
        return new self($this->id, $this->value($resource), $this->values, $this->banks, $this->unowned);
    }

    /**
     * @param array<string, string> $values by resource name
     */
    public function with(array $values): self
    {
        $values = [...$this->values, ...$values];

        return new self($this->id, $this->administratorId, $values, $this->banks, $this->unowned);
    }

    public function value(string $resource): string
    {
        return TenantRouteProbe::CALLER === $resource
            ? $this->administratorId
            : $this->values[$resource] ?? $this->unowned[$resource] ?? throw new OutOfBoundsException(\sprintf(
                '"%s" is not a resource the harness seeds. TwoOrganizations holds them.',
                $resource,
            ));
    }

    /**
     * What the value is in its own row, where the row keeps a digest of it.
     */
    public function stored(string $resource): string
    {
        return $this->values[$resource . 'Hash'] ?? $this->value($resource);
    }

    /**
     * @return array<string, string> every value of the organization, by what it is
     */
    public function own(): array
    {
        return ['organization' => $this->id, ...$this->values];
    }

    /**
     * Not who belongs to both: each of the two knows them.
     *
     * @return array<string, string> what nobody but this organization may be shown, and what nobody at all may
     */
    public function hiddenFromOthers(): array
    {
        return \array_diff_key([...$this->own(), ...$this->unowned], [TwoOrganizations::PERSON => true]);
    }

    /**
     * @return list<string>
     */
    public function documentScopes(): array
    {
        return \array_values(\array_filter(
            $this->values,
            static fn (string $resource): bool => \str_ends_with($resource, 'DocumentScope'),
            ARRAY_FILTER_USE_KEY,
        ));
    }

    /**
     * Whether an item of one of its lists is about a row of its own, somebody of another organization too included.
     */
    public function lists(string $item): bool
    {
        return self::anyIn($this->own(), $item);
    }

    /**
     * Whether a row carries a value of the organization.
     */
    public function holds(string $row): bool
    {
        return self::anyIn($this->hiddenFromOthers(), $row);
    }

    /**
     * @param array<string, string> $values
     */
    private static function anyIn(array $values, string $text): bool
    {
        return \array_any($values, static fn (string $value): bool => false !== \stripos($text, $value));
    }
}

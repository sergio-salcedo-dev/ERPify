<?php

declare(strict_types=1);

namespace Erpify\Shared\Tenancy\Infrastructure\Dbal;

use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * The organization whose rows the database shows and accepts for the statement about to run: the one the unit of
 * work acts for, unless work that names its own is running inside {@see actingFor()}.
 *
 * With none, or with anything that is not a UUID, the answer is the empty string, which every policy reads as
 * "nobody's rows".
 *
 * It also holds the people whose rows an erasure has to reach whoever those rows belong to, which only the policy of
 * the audit trail reads.
 */
final class RowSecurityOrganization
{
    public const string NONE = '';

    private ?string $named = null;

    /** @var list<string> */
    private array $erasedPeople = [];

    public function __construct(private readonly ScopedTenantContext $tenant)
    {
    }

    public function current(): string
    {
        $organizationId = $this->named ?? $this->tenant->organizationIdIfAny();

        return null !== $organizationId && Uuid::isValid($organizationId) ? $organizationId : self::NONE;
    }

    /**
     * Runs work on the rows of an organization the caller names, whoever the unit of work acts for. It is for work
     * driven by a record that carries its own organization, as an event of the log does: a projection catches up on
     * every organization's events inside whatever transaction happened to trigger it, a sign-in's included.
     *
     * It moves the database only. {@see \Erpify\Shared\Tenancy\Application\TenantContext} goes on answering what it
     * answered, so the work is statements that take the organization as an argument and never a use case that reads
     * the context: one organization in the predicate and another in the policy match no row, and nothing says so.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function actingFor(string $organizationId, callable $work): mixed
    {
        Uuid::ensure($organizationId);

        $outer = $this->named;
        $this->named = $organizationId;

        try {
            return $work();
        } finally {
            $this->named = $outer;
        }
    }

    /**
     * @return string the people an erasure is reaching, as a PostgreSQL array, or the empty string for nobody
     */
    public function erasedPeople(): string
    {
        return [] === $this->erasedPeople ? self::NONE : '{' . \implode(',', $this->erasedPeople) . '}';
    }

    /**
     * Runs work on the rows of the audit trail that name a person, whichever organization they belong to and those of
     * none included. An identity is erased from all of them at once, in the transaction of whoever asked, and that may
     * be a request, whose process has no connection the policies do not hold.
     *
     * A row the work rewrites has to stay within reach, or the policy refuses it: name the pseudonym beside the person
     * it replaces.
     *
     * @template T
     *
     * @param non-empty-list<string> $personIds
     * @param callable(): T          $work
     *
     * @return T
     */
    public function reachingRowsNaming(array $personIds, callable $work): mixed
    {
        \array_walk($personIds, static function (string $personId): void {
            Uuid::ensure($personId);
        });

        $outer = $this->erasedPeople;
        $this->erasedPeople = $personIds;

        try {
            return $work();
        } finally {
            $this->erasedPeople = $outer;
        }
    }
}

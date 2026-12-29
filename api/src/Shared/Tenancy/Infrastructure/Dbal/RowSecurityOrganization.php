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
 */
final class RowSecurityOrganization
{
    public const string NONE = '';

    private ?string $named = null;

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
}

<?php

declare(strict_types=1);

namespace Erpify\Shared\Tenancy\Infrastructure\Dbal;

use Doctrine\DBAL\Connection;

/**
 * Repeats one statement for every organization, on the application's connection and inside the caller's transaction,
 * each time under that organization's policy: a person's id leaves the tables of every company they worked in, and a
 * cap that protects the installation counts every company's rows.
 *
 * For an `Infrastructure/` adapter whose statement takes the organization as an argument, never for a use case, which
 * would read {@see \Erpify\Shared\Tenancy\Application\TenantContext} and find another organization in the policy. It
 * is not the sweep connection because it serves requests, which have no credential for that one, and because its writes
 * belong to the caller's transaction.
 *
 * The organizations come in ascending id, so two transactions that lock rows through it take them in one order.
 */
final readonly class EachOrganization
{
    public function __construct(
        private Connection $connection,
        private RowSecurityOrganization $rowSecurity,
    ) {
    }

    /**
     * @param callable(string): int $statement receives the organization and answers how many rows it counted or changed
     * @param string|null           $only      the one organization to run it for, instead of every one
     */
    public function sum(callable $statement, ?string $only = null): int
    {
        /** @var list<string> $organizationIds */
        $organizationIds = null === $only
            ? $this->connection->fetchFirstColumn('SELECT id FROM organization ORDER BY id')
            : [$only];
        $total = 0;

        foreach ($organizationIds as $organizationId) {
            $total += $this->rowSecurity->actingFor(
                $organizationId,
                static fn (): int => $statement($organizationId),
            );
        }

        return $total;
    }
}

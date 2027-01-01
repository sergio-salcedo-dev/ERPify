<?php

declare(strict_types=1);

namespace Erpify\Shared\Tenancy\Infrastructure\Registry;

/**
 * One line of a tenancy registry: the verdict on what it classifies and the clauses that qualify it.
 */
final readonly class TenancyDeclaration
{
    /**
     * @param list<string> $clauses the `::` fields after the verdict
     */
    public function __construct(
        public string $verdict,
        public array $clauses,
    ) {
    }
}

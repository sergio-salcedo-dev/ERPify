<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

/**
 * One line of a tenancy registry: what is classified, its verdict, the clauses that qualify the verdict and,
 * when the thing is not isolated yet, the story that owes it.
 *
 * @internal test support
 */
final readonly class TenancyDeclaration
{
    /**
     * @param list<string> $clauses the `::` fields after the verdict, the owing suffix excluded
     */
    public function __construct(
        public string $verdict,
        public array $clauses,
        public ?string $owedTo,
    ) {
    }

    public function isOwed(): bool
    {
        return null !== $this->owedTo;
    }
}

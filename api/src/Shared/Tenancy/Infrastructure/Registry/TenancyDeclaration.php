<?php

declare(strict_types=1);

namespace Erpify\Shared\Tenancy\Infrastructure\Registry;

/**
 * One line of a tenancy registry: what is classified, its verdict, the clauses that qualify the verdict and,
 * when the thing is not isolated yet, the story that owes it.
 */
final readonly class TenancyDeclaration
{
    /** The words the registries keep for what is still owed. No reason may use them for anything else. */
    private const string OWES = '/\b(?:unscoped|until|no policy|mt-\d+)\b/i';

    /**
     * @param list<string> $clauses the `::` fields after the verdict, the owing suffix excluded
     */
    public function __construct(
        public string $verdict,
        public array $clauses,
        public ?string $owedTo,
    ) {
    }

    /** Whether the whole line is owed, by its suffix. */
    public function isOwed(): bool
    {
        return null !== $this->owedTo;
    }

    /** Whether any part of the line is owed, whichever clause says so and however badly it is written. */
    public function owesSomething(): bool
    {
        return $this->isOwed() || 1 === \preg_match(self::OWES, \implode(' :: ', [$this->verdict, ...$this->clauses]));
    }
}

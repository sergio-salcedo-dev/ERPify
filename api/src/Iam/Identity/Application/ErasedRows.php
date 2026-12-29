<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

/**
 * How many rows one pass of an erasure reached, and how many of them are the acting organization's.
 *
 * An organization that erases a person may be told what left its own rows and nothing of what left another's, because a
 * count above zero there would say the person was known to somebody else. An erasure that acts for no organization has
 * nothing to keep apart, and both numbers are one.
 */
final readonly class ErasedRows
{
    public function __construct(
        public int $ownedHere,
        public int $total,
    ) {
    }

    /**
     * Runs the pass over the acting organization's rows first and over all that is left after, so that the two are
     * counted by the pass itself and never by a second reading.
     *
     * @param callable(string|null): int $pass answers how many rows it reached of the organization it is given, or of
     *                                         every one and of none
     */
    public static function countedBy(callable $pass, ?string $organizationId): self
    {
        $ownedHere = null === $organizationId ? 0 : $pass($organizationId);
        $total = $ownedHere + $pass(null);

        return new self(null === $organizationId ? $total : $ownedHere, $total);
    }

    /** With as many more of the acting organization's own. */
    public function with(int $ownedHere): self
    {
        return new self($this->ownedHere + $ownedHere, $this->total + $ownedHere);
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Application\Upload;

/**
 * What one scheduled sweep may spend. `$limit` counts the items it finishes, but a page of candidates that never
 * leaves the candidate set (an object lost from the volume, a row whose handling keeps failing) would otherwise be
 * walked in full every tick, so the run also stops after examining a multiple of the limit.
 *
 * **A run of failures in a row sets its organization aside, and the run goes on with the others**: the rows of one
 * organization that keep failing sit at the head of the queue at every tick, and stopping there would leave every other
 * organization unserved for as long as they do. Once {@see MAX_ORGANIZATIONS_SET_ASIDE} have been set aside the cause
 * is the store or the database, and the run stops.
 */
final class SweepBudget
{
    /** Candidates examined per unit of the limit before the run gives up looking for more to finish. */
    public const int EXAMINED_PER_LIMIT = 10;

    /** Failures of one organization in a row after which the run takes no more of its items. */
    public const int MAX_CONSECUTIVE_FAILURES = 5;

    /** Organizations set aside after which the cause is the store or the database, not one organization's rows. */
    public const int MAX_ORGANIZATIONS_SET_ASIDE = 10;

    private int $finished = 0;

    private int $examined = 0;

    /** @var array<string, int> failures in a row, by organization */
    private array $failuresInARow = [];

    public function __construct(private readonly int $limit)
    {
    }

    public function exhausted(): bool
    {
        return $this->limit < 1
            || $this->finished >= $this->limit
            || $this->examined >= $this->limit * self::EXAMINED_PER_LIMIT
            || \count($this->setAside()) >= self::MAX_ORGANIZATIONS_SET_ASIDE;
    }

    public function finished(string $organizationId): void
    {
        ++$this->finished;
        ++$this->examined;
        $this->failuresInARow[$organizationId] = 0;
    }

    /** An item looked at and left as it is: nothing finished, nothing broken. */
    public function passed(string $organizationId): void
    {
        ++$this->examined;
        $this->failuresInARow[$organizationId] = 0;
    }

    public function failed(string $organizationId): void
    {
        ++$this->examined;
        $this->failuresInARow[$organizationId] = ($this->failuresInARow[$organizationId] ?? 0) + 1;
    }

    public function finishedCount(): int
    {
        return $this->finished;
    }

    public function hasSetAside(string $organizationId): bool
    {
        return ($this->failuresInARow[$organizationId] ?? 0) >= self::MAX_CONSECUTIVE_FAILURES;
    }

    /**
     * @return list<string> the organizations whose items this run takes no more
     */
    public function setAside(): array
    {
        return \array_values(\array_filter(\array_keys($this->failuresInARow), $this->hasSetAside(...)));
    }
}

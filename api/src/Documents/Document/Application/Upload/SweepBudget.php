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
 *
 * **An organization has a share of what a run examines.** Items looked at and left as they are stay at the head of the
 * queue, so once {@see EXAMINED_PER_ORGANIZATION} times the limit of them are one organization's, the run leaves the
 * rest of that organization's out too, and says nothing: none of them failed.
 */
final class SweepBudget
{
    /** Candidates examined per unit of the limit before the run gives up looking for more to finish. */
    public const int EXAMINED_PER_LIMIT = 25;

    /** Of those, one organization's that end with nothing finished: a fifth of the run, whoever else is waiting. */
    public const int EXAMINED_PER_ORGANIZATION = 5;

    /** Failures of one organization in a row after which the run takes no more of its items. */
    public const int MAX_CONSECUTIVE_FAILURES = 5;

    /** Organizations set aside after which the cause is the store or the database, not one organization's rows. */
    public const int MAX_ORGANIZATIONS_SET_ASIDE = 10;

    private int $finished = 0;

    private int $examined = 0;

    /** @var array<string, int> failures in a row, by organization */
    private array $failuresInARow = [];

    /** @var array<string, int> items examined and not finished, by organization */
    private array $unfinished = [];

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
        $this->leftUnfinished($organizationId);
        $this->failuresInARow[$organizationId] = 0;
    }

    public function failed(string $organizationId): void
    {
        $this->leftUnfinished($organizationId);
        $this->failuresInARow[$organizationId] = ($this->failuresInARow[$organizationId] ?? 0) + 1;
    }

    public function finishedCount(): int
    {
        return $this->finished;
    }

    /** Whether the run takes no more of the organization's items: they keep failing, or it has had its share. */
    public function leavesOut(string $organizationId): bool
    {
        return $this->keepsFailing($organizationId)
            || ($this->unfinished[$organizationId] ?? 0) >= $this->limit * self::EXAMINED_PER_ORGANIZATION;
    }

    /**
     * @return list<string> the organizations whose items this run takes no more, for the next page to skip
     */
    public function leftOut(): array
    {
        return \array_values(\array_filter(\array_keys($this->unfinished), $this->leavesOut(...)));
    }

    /**
     * @return list<string> the organizations left out because their items keep failing, for the log
     */
    public function setAside(): array
    {
        return \array_values(\array_filter(\array_keys($this->failuresInARow), $this->keepsFailing(...)));
    }

    private function keepsFailing(string $organizationId): bool
    {
        return ($this->failuresInARow[$organizationId] ?? 0) >= self::MAX_CONSECUTIVE_FAILURES;
    }

    private function leftUnfinished(string $organizationId): void
    {
        ++$this->examined;
        $this->unfinished[$organizationId] = ($this->unfinished[$organizationId] ?? 0) + 1;
    }
}

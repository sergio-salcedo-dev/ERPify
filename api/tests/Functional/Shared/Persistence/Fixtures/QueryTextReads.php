<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Persistence\Fixtures;

/**
 * The first query text read off each builder a recording manager or connection handed out, per builder and in
 * the order the builders were created. A keyset entry point reads the base query's text before it adds a
 * filter, an order or a cursor predicate to it, so the first read of the builder a repository authored its
 * base query on is the text the cursor fingerprint seals. Kept per builder because a repository may create
 * more than one: taking the first read overall would let an auxiliary builder stand in for the base query.
 *
 * @internal
 */
final class QueryTextReads
{
    /** @var array<int, string|null> by slot; `null` for a builder nothing has read yet */
    private array $firstReads = [];

    /**
     * @return int the slot the new builder reports under
     */
    public function builderCreated(): int
    {
        $slot = \count($this->firstReads);
        $this->firstReads[$slot] = null;

        return $slot;
    }

    public function record(int $slot, string $text): void
    {
        $this->firstReads[$slot] ??= $text;
    }

    /**
     * The first read of every builder created since the last call, and a clean slate for the next request.
     *
     * @return list<string|null>
     */
    public function take(): array
    {
        $taken = \array_values($this->firstReads);
        $this->firstReads = [];

        return $taken;
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Persistence\Fixtures;

/**
 * Every query text read off the builders one recording manager or connection handed out, in the order they
 * were read. The first read after a builder is created is the one the keyset fingerprint seals: both keyset
 * entry points read the base query's text before they add a filter, an order or a cursor predicate to it.
 *
 * @internal
 */
final class QueryTextReads
{
    /** @var list<string> */
    private array $texts = [];

    public function record(string $text): void
    {
        $this->texts[] = $text;
    }

    /**
     * The first text read since the last call, and a clean slate for the next request.
     */
    public function takeFirst(): ?string
    {
        $first = $this->texts[0] ?? null;
        $this->texts = [];

        return $first;
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Tests\Fixtures\OpenApi;

final readonly class WidgetResource
{
    /**
     * @param list<string>             $tags
     * @param array<string, int>       $stock
     * @param list<WidgetPartResource> $parts
     */
    public function __construct(
        public string $id,
        public int $size,
        public ?string $note,
        public Colour $colour,
        public array $tags,
        public array $stock,
        public array $parts,
    ) {
    }
}

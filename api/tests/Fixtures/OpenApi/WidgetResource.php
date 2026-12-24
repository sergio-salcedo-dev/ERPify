<?php

declare(strict_types=1);

namespace Erpify\Tests\Fixtures\OpenApi;

use ArrayObject;
use Symfony\Component\Uid\Uuid;

final readonly class WidgetResource
{
    /**
     * @param list<string>                              $tags
     * @param ArrayObject<string, int>                  $stock
     * @param list<WidgetPartResource>                  $parts
     * @param list<array{seq: int, note?: string|null}> $history
     */
    public function __construct(
        public string $id,
        public int $size,
        public ?string $note,
        public Colour $colour,
        public array $tags = [],
        public ArrayObject $stock = new ArrayObject(),
        public array $parts = [],
        public array $history = [],
        public ?Uuid $ownerId = null,
    ) {
    }
}

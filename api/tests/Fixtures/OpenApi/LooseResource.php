<?php

declare(strict_types=1);

namespace Erpify\Tests\Fixtures\OpenApi;

/**
 * Three members a response schema cannot state: an array of anything, a string-keyed PHP array (written `[]`
 * when empty) and a property with no type at all.
 */
final readonly class LooseResource
{
    /**
     * @param array<string, int> $stock
     *
     * @phpstan-ignore missingType.iterableValue (a bare array is the case under test)
     */
    public function __construct(
        public array $anything = [],
        public array $stock = [],
        public mixed $untyped = null,
    ) {
    }
}

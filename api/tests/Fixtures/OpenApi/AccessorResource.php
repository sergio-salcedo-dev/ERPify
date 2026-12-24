<?php

declare(strict_types=1);

namespace Erpify\Tests\Fixtures\OpenApi;

final readonly class AccessorResource
{
    public function __construct(public string $id)
    {
    }

    public function isFresh(): bool
    {
        return true;
    }
}

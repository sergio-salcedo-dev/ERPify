<?php

declare(strict_types=1);

namespace Erpify\Tests\Fixtures\OpenApi\Reserved;

/**
 * A DTO whose short name is one of the shared hand-written schemas.
 */
final readonly class Pagination
{
    public function __construct(public int $page = 1)
    {
    }
}

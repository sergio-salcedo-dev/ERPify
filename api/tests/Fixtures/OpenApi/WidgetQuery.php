<?php

declare(strict_types=1);

namespace Erpify\Tests\Fixtures\OpenApi;

final readonly class WidgetQuery
{
    public function __construct(public ?string $after = null, public ?int $limit = null)
    {
    }
}

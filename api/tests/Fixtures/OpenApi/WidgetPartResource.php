<?php

declare(strict_types=1);

namespace Erpify\Tests\Fixtures\OpenApi;

final readonly class WidgetPartResource
{
    public function __construct(public string $name, public ?Colour $colour)
    {
    }
}

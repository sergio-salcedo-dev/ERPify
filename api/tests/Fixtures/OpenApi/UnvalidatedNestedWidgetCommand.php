<?php

declare(strict_types=1);

namespace Erpify\Tests\Fixtures\OpenApi;

/**
 * Holds a DTO the validator never descends into: no `#[Assert\Valid]`.
 */
final readonly class UnvalidatedNestedWidgetCommand
{
    public function __construct(public CreateWidgetCommand $unvalidated = new CreateWidgetCommand())
    {
    }
}

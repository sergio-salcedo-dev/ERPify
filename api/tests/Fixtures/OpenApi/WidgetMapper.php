<?php

declare(strict_types=1);

namespace Erpify\Tests\Fixtures\OpenApi;

use Erpify\Shared\Search\Domain\Page;

/**
 * @SuppressWarnings("PHPMD.BooleanArgumentFlag") the flag exists to give `toEither()` two real return types
 */
final readonly class WidgetMapper
{
    public function toResource(): WidgetResource
    {
        return new WidgetResource('w', 1, null, Colour::Red, [], [], []);
    }

    public function find(string $id, int $page): WidgetResource
    {
        return new WidgetResource($id, $page, null, Colour::Red, [], [], []);
    }

    public function named(string $name): WidgetResource
    {
        return new WidgetResource($name, 1, null, Colour::Red, [], [], []);
    }

    public function toEither(bool $part = false): WidgetPartResource|WidgetResource
    {
        return $part ? new WidgetPartResource('p', null) : $this->toResource();
    }

    /**
     * @return list<WidgetResource>
     */
    public function toResources(): array
    {
        return [$this->toResource()];
    }

    /**
     * @return Page<WidgetResource>
     */
    public function toPage(): Page
    {
        return new Page($this->toResources(), false, false);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [];
    }
}

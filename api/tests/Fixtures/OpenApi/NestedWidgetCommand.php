<?php

declare(strict_types=1);

namespace Erpify\Tests\Fixtures\OpenApi;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class NestedWidgetCommand
{
    public function __construct(
        #[Assert\Valid]
        public CreateWidgetCommand $validated = new CreateWidgetCommand(),
    ) {
    }
}

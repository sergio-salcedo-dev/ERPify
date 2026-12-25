<?php

declare(strict_types=1);

namespace Erpify\Tests\Fixtures\OpenApi;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class OptionalWidgetCommand
{
    public function __construct(
        #[Assert\Length(max: 40)]
        public string $name = '',
        #[Assert\Length(max: 200)]
        public string $note = '',
    ) {
    }
}

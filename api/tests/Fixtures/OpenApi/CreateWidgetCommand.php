<?php

declare(strict_types=1);

namespace Erpify\Tests\Fixtures\OpenApi;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * @SuppressWarnings("PHPMD.BooleanArgumentFlag") a payload DTO with a boolean member
 */
final readonly class CreateWidgetCommand
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 40)]
        public string $name = '',
        public int $size = 1,
        #[Assert\Uuid]
        public ?string $ownerId = null,
        #[Assert\NotNull]
        public ?Colour $colour = null,
        #[Assert\Positive]
        #[Assert\LessThanOrEqual(9)]
        public int $priority = 1,
        public bool $fragile = false,
    ) {
    }
}

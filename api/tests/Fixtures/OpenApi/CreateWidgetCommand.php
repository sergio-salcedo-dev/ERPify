<?php

declare(strict_types=1);

namespace Erpify\Tests\Fixtures\OpenApi;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * @SuppressWarnings("PHPMD.BooleanArgumentFlag") a payload DTO with a boolean member
 * @SuppressWarnings("PHPMD.ExcessiveParameterList") one member per constraint reading under test
 */
final readonly class CreateWidgetCommand
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(min: 2, max: 40)]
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
        // `Length` measures the empty string too, so a floor refuses the empty default. A sequence states its rules.
        #[Assert\Sequentially([new Assert\Length(min: 3, max: 8)])]
        public string $code = '',
        // Blank is refused, but the default is not blank: the member may be left out.
        #[Assert\NotBlank]
        public string $unit = 'kg',
        // `Choice` lets `null` through.
        #[Assert\Choice(choices: ['A', 'B'])]
        public ?string $grade = null,
        // A list of what is FORBIDDEN is not a closed set of what is allowed.
        #[Assert\Choice(choices: ['legacy'], match: false)]
        public string $channel = 'web',
        // A closed set narrower than the enum the member is typed as.
        #[Assert\Choice(choices: [Colour::Red])]
        public Colour $tint = Colour::Red,
    ) {
    }
}

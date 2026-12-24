<?php

declare(strict_types=1);

namespace Erpify\Iam\Preferences\Infrastructure\Http;

use Erpify\Iam\Preferences\Domain\Enum\Theme;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The whole preferences representation a person submits. Every preference is required: the write replaces
 * the set, it does not patch it.
 */
final readonly class UpdateMyPreferencesRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Choice(callback: [Theme::class, 'values'])]
        public string $theme = '',
    ) {
    }

    public function theme(): Theme
    {
        return Theme::from($this->theme);
    }
}

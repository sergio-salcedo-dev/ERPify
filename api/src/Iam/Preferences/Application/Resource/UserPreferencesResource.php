<?php

declare(strict_types=1);

namespace Erpify\Iam\Preferences\Application\Resource;

/**
 * The wire shape of a person's own preferences. It names no person: the route answers only for the caller.
 */
final readonly class UserPreferencesResource
{
    public function __construct(
        public string $theme,
    ) {
    }
}

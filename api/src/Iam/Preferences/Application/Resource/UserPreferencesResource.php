<?php

declare(strict_types=1);

namespace Erpify\Iam\Preferences\Application\Resource;

/**
 * The wire shape of a person's own preferences. It names no person: the route answers only for the caller.
 *
 * A `null` member means nothing is stored for it — the person never chose. It is an answer only: a write
 * leaves out the preference it does not choose.
 */
final readonly class UserPreferencesResource
{
    public function __construct(
        public ?string $theme,
        public ?string $language,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Iam\Preferences\Infrastructure\Http;

use Erpify\Iam\Preferences\Application\Resource\UserPreferencesResource;
use Erpify\Iam\Preferences\Domain\Entity\UserPreferences;

final readonly class UserPreferencesResourceMapper
{
    public function toResource(?UserPreferences $preferences): UserPreferencesResource
    {
        return new UserPreferencesResource(
            theme: $preferences?->theme()?->value,
            language: $preferences?->language()?->value,
        );
    }
}

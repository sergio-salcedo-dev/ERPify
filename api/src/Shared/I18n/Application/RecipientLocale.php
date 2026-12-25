<?php

declare(strict_types=1);

namespace Erpify\Shared\I18n\Application;

use Erpify\Shared\I18n\Domain\Locale;

/**
 * The language a person chose to be addressed in, for whoever writes to them outside their own request.
 *
 * The context that owns the choice implements it, so a sender in any other context learns the language without
 * knowing where it is kept.
 */
interface RecipientLocale
{
    /**
     * `null` when the person never chose one, holds one the application does not speak, or is not known here. It
     * reads the store each time: a worker outlives many choices.
     */
    public function chosenBy(string $userId): ?Locale;
}

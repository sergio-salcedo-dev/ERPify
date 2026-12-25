<?php

declare(strict_types=1);

namespace Erpify\Shared\ErrorContract\Application;

use Erpify\Shared\I18n\Domain\Locale;

/**
 * A problem and the language its sentences are actually written in, which is not always the one that was asked for.
 */
final readonly class LocalisedProblem
{
    public function __construct(
        public ProblemDetails $problem,
        public Locale $language,
    ) {
    }
}

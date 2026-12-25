<?php

declare(strict_types=1);

namespace Erpify\Tests\Double\I18n;

use Erpify\Shared\I18n\Application\RecipientLocale;
use Erpify\Shared\I18n\Domain\Locale;
use Override;
use Throwable;

/**
 * Everybody chose `$chosen`, or nobody chose; `$failure` stands for a store that cannot be read. Records who was
 * asked about.
 */
final class FixedRecipientLocale implements RecipientLocale
{
    /** @var list<string> */
    public array $askedAbout = [];

    public function __construct(
        private readonly ?Locale $chosen = null,
        private readonly ?Throwable $failure = null,
    ) {
    }

    #[Override]
    public function chosenBy(string $userId): ?Locale
    {
        $this->askedAbout[] = $userId;

        if ($this->failure instanceof Throwable) {
            throw $this->failure;
        }

        return $this->chosen;
    }
}

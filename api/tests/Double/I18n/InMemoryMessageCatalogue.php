<?php

declare(strict_types=1);

namespace Erpify\Tests\Double\I18n;

use Erpify\Shared\I18n\Application\MessageCatalogue;
use Erpify\Shared\I18n\Domain\Locale;
use Override;
use Throwable;

/**
 * Spanish messages held in memory, whatever the domain; `$failure` stands for a catalogue that cannot be read.
 */
final readonly class InMemoryMessageCatalogue implements MessageCatalogue
{
    /**
     * @param array<string, string> $spanish by key
     */
    public function __construct(
        private array $spanish = [],
        private ?Throwable $failure = null,
    ) {
    }

    #[Override]
    public function find(string $domain, string $key, Locale $locale, array $arguments = []): ?string
    {
        if ($this->failure instanceof Throwable) {
            throw $this->failure;
        }

        return Locale::ES === $locale ? ($this->spanish[$key] ?? null) : null;
    }
}

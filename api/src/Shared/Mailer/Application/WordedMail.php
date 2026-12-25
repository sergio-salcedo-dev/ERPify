<?php

declare(strict_types=1);

namespace Erpify\Shared\Mailer\Application;

use Erpify\Shared\I18n\Domain\Locale;
use LogicException;

/**
 * The phrases of one mail, all in one language: `$locale` is the language they are in, which is the one the body
 * declares.
 *
 * The texts are plain. Whoever prints one into HTML escapes it whole, arguments included.
 */
final readonly class WordedMail
{
    /**
     * @param array<string, string> $texts by the name the sender gave each phrase
     */
    public function __construct(
        public Locale $locale,
        private array $texts,
    ) {
    }

    public function text(string $part): string
    {
        return $this->texts[$part] ?? throw new LogicException(\sprintf('The mail has no part "%s".', $part));
    }

    public function has(string $part): bool
    {
        return isset($this->texts[$part]);
    }
}

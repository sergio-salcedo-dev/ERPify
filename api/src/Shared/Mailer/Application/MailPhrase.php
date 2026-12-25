<?php

declare(strict_types=1);

namespace Erpify\Shared\Mailer\Application;

/**
 * One sentence of a mail, by its key in the mail catalogue, not yet in any language.
 *
 * Built with a literal key and a literal list of argument names, which is what lets the coverage gate read both from
 * the source and compare them with the two catalogues.
 */
final readonly class MailPhrase
{
    /**
     * @param array<string, int|string> $arguments the values of the phrase's ICU placeholders, unescaped
     */
    public function __construct(
        public string $key,
        public array $arguments = [],
    ) {
    }
}

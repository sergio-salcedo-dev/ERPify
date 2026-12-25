<?php

declare(strict_types=1);

namespace Erpify\Shared\I18n\Infrastructure;

use Erpify\Shared\I18n\Application\MessageCatalogue;
use Erpify\Shared\I18n\Domain\Locale;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Names the locale on every call and never sets the translator's own, so nothing else rendered in the process —
 * the message the validator writes, a log record, the next request of the same worker — changes language with it.
 */
final readonly class SymfonyMessageCatalogue implements MessageCatalogue
{
    public function __construct(
        // Named, because the container autowires no intersection of types.
        #[Autowire(service: 'translator')]
        private TranslatorBagInterface&TranslatorInterface $translator,
    ) {
    }

    public function find(
        string $domain,
        string $key,
        Locale $locale,
        array $arguments = [],
        ?int $count = null,
    ): ?string {
        // `defines()` and not `has()`: the second also answers for the fallback catalogues.
        if (!$this->translator->getCatalogue($locale->value)->defines($key, $domain)) {
            return null;
        }

        // `%count%` is the argument the translator reads to choose between the forms a `|` separates.
        $parameters = null === $count ? $arguments : ['%count%' => $count] + $arguments;

        return $this->translator->trans($key, $parameters, $domain, $locale->value);
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Shared\Mailer\Application;

use Erpify\Shared\I18n\Application\MessageCatalogue;
use Erpify\Shared\I18n\Domain\Locale;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Words a whole mail in one language.
 *
 * A mail that cannot be worded whole in the language asked for goes out whole in another, the source language first,
 * and says so in the log: half a security notice in each language would read as a forgery, and one that is not sent
 * reads as nothing having happened.
 */
final readonly class MailWording
{
    /** The catalogue holding every phrase of every mail, in each language. */
    public const string DOMAIN = 'mail';

    public function __construct(
        private MessageCatalogue $messages,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param array<string, MailPhrase> $phrases by the name each part of the mail is read back under
     */
    public function word(array $phrases, Locale $locale): WordedMail
    {
        foreach ($this->languagesInOrder($locale) as $language) {
            $mail = $this->wordedIn($language, $phrases);

            if ($mail instanceof WordedMail) {
                return $mail;
            }
        }

        throw MailCannotBeWorded::inAnyLanguage();
    }

    /**
     * @return list<Locale>
     */
    private function languagesInOrder(Locale $asked): array
    {
        $languages = [$asked];

        foreach ([Locale::source(), ...Locale::cases()] as $language) {
            if (!\in_array($language, $languages, true)) {
                $languages[] = $language;
            }
        }

        return $languages;
    }

    /**
     * @param array<string, MailPhrase> $phrases
     */
    private function wordedIn(Locale $locale, array $phrases): ?WordedMail
    {
        $texts = [];

        foreach ($phrases as $part => $phrase) {
            $text = $this->textOf($phrase, $locale);

            if (null === $text) {
                return null;
            }

            $texts[$part] = $text;
        }

        return new WordedMail($locale, $texts);
    }

    private function textOf(MailPhrase $phrase, Locale $locale): ?string
    {
        $failure = null;

        try {
            $text = $this->messages->find(self::DOMAIN, $phrase->key, $locale, $phrase->arguments);
        } catch (Throwable $failure) {
            $text = null;
        }

        if (null === $text) {
            $this->warnOfAMissingPhrase($phrase, $locale, $failure);
        }

        return $text;
    }

    /** The key and never the arguments, which can hold what a person typed. */
    private function warnOfAMissingPhrase(MailPhrase $phrase, Locale $locale, ?Throwable $failure): void
    {
        try {
            $this->logger->warning('Mail phrase not available in this language.', [
                'key' => $phrase->key,
                'locale' => $locale->value,
                'failure_class' => $failure instanceof Throwable ? $failure::class : null,
            ]);
        } catch (Throwable) {
            // The mail is still worded in another language.
        }
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Shared\ErrorContract\Application;

use Erpify\Shared\I18n\Application\MessageCatalogue;
use Erpify\Shared\I18n\Domain\Locale;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Words a problem in the reader's language, as the last step before it is written: the exception, the log line and
 * the tracker event were all built from the original.
 *
 * The catalogue is keyed by `type`, a closed vocabulary the code owns, never by the title. A title can hold a
 * framework's sentence or a value from the request, and looking one up would let a caller choose the message.
 * Two failures that share a type therefore share a translated title, which is what RFC 9457 asks of a title and
 * what keeps an answer that is deliberately uniform, like a refused sign-in, uniform in every language.
 *
 * A problem that cannot be worded whole in the requested language is answered whole in the original, and says so.
 */
final readonly class ProblemLocaliser
{
    /** The catalogue holding one title per problem `type`. */
    public const string DOMAIN = 'problems';

    public function __construct(
        private MessageCatalogue $messages,
        private LoggerInterface $logger,
    ) {
    }

    public function localise(ProblemDetails $problem, Locale $locale): LocalisedProblem
    {
        $title = Locale::source() === $locale || null !== $problem->detail ? null : $this->titleOf($problem, $locale);

        return null === $title
            ? new LocalisedProblem($problem, Locale::source())
            : new LocalisedProblem($problem->withTitle($title), $locale);
    }

    /**
     * A catalogue that cannot be read costs the translation, and a log that cannot be written the warning, never
     * the answer: propagated, either would turn the client's 4xx into the pipeline's last-resort 500.
     */
    private function titleOf(ProblemDetails $problem, Locale $locale): ?string
    {
        $failure = null;

        try {
            $title = $this->messages->find(self::DOMAIN, $problem->type, $locale);
        } catch (Throwable $failure) {
            $title = null;
        }

        if (null === $title) {
            $this->warnOfAMissingTitle($problem, $locale, $failure);
        }

        return $title;
    }

    private function warnOfAMissingTitle(ProblemDetails $problem, Locale $locale, ?Throwable $failure): void
    {
        try {
            $this->logger->warning('Problem title not available in the requested language.', [
                'type' => $problem->type,
                'locale' => $locale->value,
                'failure_class' => $failure instanceof Throwable ? $failure::class : null,
            ]);
        } catch (Throwable) {
            // The answer is already decided.
        }
    }
}

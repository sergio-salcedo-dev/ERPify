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
 * A violation is looked up by its constraint's own sentence, the one the English was written from, and filled with
 * what filled the English.
 *
 * A problem that cannot be worded whole in the requested language is answered whole in the original, and says so.
 */
final readonly class ProblemLocaliser
{
    /** The catalogue holding one title per problem `type`. */
    public const string DOMAIN = 'problems';

    /** The catalogue holding the validation messages, by the constraint's own sentence: the validator's. */
    public const string VIOLATIONS_DOMAIN = 'validators';

    public function __construct(
        private MessageCatalogue $messages,
        private LoggerInterface $logger,
    ) {
    }

    public function localise(ProblemDetails $problem, Locale $locale): LocalisedProblem
    {
        $worded = Locale::source() === $locale || null !== $problem->detail ? null : $this->worded($problem, $locale);

        return $worded instanceof ProblemDetails
            ? new LocalisedProblem($worded, $locale)
            : new LocalisedProblem($problem, Locale::source());
    }

    /**
     * The whole problem in `$locale`, or `null` as soon as one sentence of it has no translation.
     */
    private function worded(ProblemDetails $problem, Locale $locale): ?ProblemDetails
    {
        $title = $this->find(self::DOMAIN, $problem->type, $locale);

        if (!\is_string($title)) {
            $this->warnOfAMissing('Problem title', $problem, $locale, $title);

            return null;
        }

        $violations = [];

        foreach ($problem->violations() as $violation) {
            $message = $violation instanceof ProblemViolation && null !== $violation->template
                ? $this->find(
                    self::VIOLATIONS_DOMAIN,
                    $violation->template,
                    $locale,
                    $violation->arguments,
                    $violation->count,
                )
                : null;

            if (!$violation instanceof ProblemViolation || !\is_string($message)) {
                $this->warnOfAMissing('Violation message', $problem, $locale, $message);

                return null;
            }

            $violations[] = $violation->withMessage($message);
        }

        return $problem->reworded($title, $violations);
    }

    /**
     * A catalogue that cannot be read costs the translation, never the answer: propagated, it would turn the
     * client's 4xx into the pipeline's last-resort 500.
     *
     * @param array<string, string> $arguments
     */
    private function find(
        string $domain,
        string $key,
        Locale $locale,
        array $arguments = [],
        ?int $count = null,
    ): string|Throwable|null {
        try {
            return $this->messages->find($domain, $key, $locale, $arguments, $count);
        } catch (Throwable $failure) {
            return $failure;
        }
    }

    /**
     * The record names the type and never the sentence that was looked up: a violation's can be a framework's own,
     * written about the request. A log that cannot be written costs the warning and not the answer.
     */
    private function warnOfAMissing(
        string $what,
        ProblemDetails $problem,
        Locale $locale,
        ?Throwable $failure,
    ): void {
        try {
            $this->logger->warning($what . ' not available in the requested language.', [
                'type' => $problem->type,
                'locale' => $locale->value,
                'failure_class' => $failure instanceof Throwable ? $failure::class : null,
            ]);
        } catch (Throwable) {
            // The answer is already decided.
        }
    }
}

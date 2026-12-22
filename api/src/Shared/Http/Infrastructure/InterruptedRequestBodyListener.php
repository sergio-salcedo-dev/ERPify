<?php

declare(strict_types=1);

namespace Erpify\Shared\Http\Infrastructure;

use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Erpify\Shared\Http\Domain\Exception\RequestBodyIncomplete;
use Erpify\Shared\Http\Domain\Exception\RequestBodyTooLarge;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Throwable;

/**
 * Classifies the two failures FrankenPHP raises from any read of `php://input` — the client stopped sending, or a body
 * of undeclared length ran past the edge's bound — as the client errors they are.
 *
 * Any route that reads a body can meet them, the anonymous login included, and unclassified each is an
 * `unhandled-exception`: a CRITICAL record that flushes the buffered log, and a Sentry event, for a client that hung up.
 *
 * The wire answer is not decided here: FrankenPHP replaces the response of such a request with its own bare 400 or 413,
 * whatever the application returns. The markers carry the same two statuses, so the log agrees with what was sent.
 */
#[AsEventListener(event: KernelEvents::EXCEPTION, priority: self::PRIORITY)]
final readonly class InterruptedRequestBodyListener
{
    /** Above Sentry's own exception listener (128), which would otherwise report the unclassified throwable. */
    public const int PRIORITY = 256;

    /**
     * Named as strings because the server declares these classes and the CLI SAPI, where tests and analysis run, does
     * not have them.
     */
    private const string INCOMPLETE = 'FrankenPHP\RequestBodyIncompleteException';

    private const string TOO_LARGE = 'FrankenPHP\RequestBodyTooLargeException';

    public function __invoke(ExceptionEvent $event): void
    {
        $classified = $this->classify($event->getThrowable());

        if ($classified instanceof DomainException) {
            $event->setThrowable($classified);
        }
    }

    private function classify(Throwable $throwable): ?DomainException
    {
        for ($candidate = $throwable; $candidate instanceof Throwable; $candidate = $candidate->getPrevious()) {
            if (\is_a($candidate, self::INCOMPLETE)) {
                return RequestBodyIncomplete::because($throwable);
            }

            if (\is_a($candidate, self::TOO_LARGE)) {
                return RequestBodyTooLarge::because($throwable);
            }
        }

        return null;
    }
}

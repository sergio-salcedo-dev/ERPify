<?php

declare(strict_types=1);

namespace Erpify\Shared\Http\Infrastructure;

use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Erpify\Shared\Http\Domain\Exception\RequestBodyIncomplete;
use Erpify\Shared\Http\Domain\Exception\RequestBodyTooLarge;
use Throwable;

/**
 * Recognises the two failures FrankenPHP raises from a read of `php://input` — the client stopped sending, or a body of
 * undeclared length ran past the edge's bound — and names each as the client error it is.
 */
final class InterruptedRequestBody
{
    /**
     * Named as strings because the server declares these classes and the CLI SAPI, where tests and analysis run, does
     * not have them.
     */
    private const string INCOMPLETE = 'FrankenPHP\RequestBodyIncompleteException';

    private const string TOO_LARGE = 'FrankenPHP\RequestBodyTooLargeException';

    /**
     * The client error behind the throwable, or behind anything it wraps; null when no interrupted body is involved.
     */
    public static function classify(Throwable $throwable): ?DomainException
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

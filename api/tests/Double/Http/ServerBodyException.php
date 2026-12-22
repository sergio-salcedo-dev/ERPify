<?php

declare(strict_types=1);

namespace Erpify\Tests\Double\Http;

use Exception;
use LogicException;
use Throwable;

/**
 * The exceptions FrankenPHP raises from a read of the request body. The server declares them and the CLI SAPI does not,
 * so each name is aliased onto a local stand-in the first time it is asked for.
 */
final class ServerBodyException
{
    private const string INCOMPLETE = 'FrankenPHP\RequestBodyIncompleteException';

    private const string TOO_LARGE = 'FrankenPHP\RequestBodyTooLargeException';

    public static function incomplete(): Throwable
    {
        if (!\class_exists(self::INCOMPLETE, false)) {
            $standIn = new class extends Exception {
            };
            \class_alias($standIn::class, self::INCOMPLETE);
        }

        return self::named(self::INCOMPLETE);
    }

    public static function tooLarge(): Throwable
    {
        if (!\class_exists(self::TOO_LARGE, false)) {
            $standIn = new class extends Exception {
            };
            \class_alias($standIn::class, self::TOO_LARGE);
        }

        return self::named(self::TOO_LARGE);
    }

    private static function named(string $name): Throwable
    {
        $exception = new $name('from the server');

        if (!$exception instanceof Throwable) {
            throw new LogicException($name . ' is not a throwable.');
        }

        return $exception;
    }
}

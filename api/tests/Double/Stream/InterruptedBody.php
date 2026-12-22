<?php

declare(strict_types=1);

namespace Erpify\Tests\Double\Stream;

use Erpify\Tests\Double\Http\ServerBodyException;
use Throwable;

// phpcs:disable PSR1.Methods.CamelCapsMethodName -- the `stream_*` names are the streamWrapper protocol's

/**
 * A request body that hands over a few bytes and then throws from the next read, which is how FrankenPHP reports a
 * client that stopped sending. Addressed by name rather than opened here, because its readers open their own input.
 *
 * @SuppressWarnings("PHPMD.CamelCaseMethodName") the stream wrapper protocol fixes these names
 */
final class InterruptedBody
{
    private const string PROTOCOL = 'erpify-interrupted-body';

    private const string ARRIVED = 'the part that arrived';

    /** @var resource|null set by PHP on every wrapper instance */
    public $context;

    private static ?Throwable $failure = null;

    private bool $handedOver = false;

    /** The address to open; every read past the first bytes throws the given failure. */
    public static function failingWith(Throwable $failure): string
    {
        if (!\in_array(self::PROTOCOL, \stream_get_wrappers(), true)) {
            \stream_wrapper_register(self::PROTOCOL, self::class);
        }

        self::$failure = $failure;

        return self::PROTOCOL . '://body';
    }

    /** The address of a body whose client stopped sending. */
    public static function cutByTheClient(): string
    {
        return self::failingWith(ServerBodyException::incomplete());
    }

    public function stream_open(): bool
    {
        return true;
    }

    public function stream_read(): string
    {
        if ($this->handedOver && self::$failure instanceof Throwable) {
            throw self::$failure;
        }

        $this->handedOver = true;

        return self::ARRIVED;
    }

    public function stream_eof(): bool
    {
        return false;
    }
}

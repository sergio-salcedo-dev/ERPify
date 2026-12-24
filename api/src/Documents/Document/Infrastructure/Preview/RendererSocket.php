<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Infrastructure\Preview;

/**
 * One TCP connection to the page renderer. A refused connect, a closed peer and a timed-out read each raise a PHP
 * warning that the caller turns into a typed outcome, and the warning would otherwise reach the log with the
 * renderer's address in it; the handler that swallows it is scoped to the one call and restored in `finally`.
 */
final class RendererSocket
{
    /**
     * @param resource $stream
     */
    private function __construct(private $stream)
    {
    }

    /**
     * @SuppressWarnings("PHPMD.UnusedLocalVariable") `stream_socket_client` fills the error pair by reference
     */
    public static function open(string $address, int $timeoutSeconds): ?self
    {
        \set_error_handler(static fn (): bool => true);

        try {
            $stream = \stream_socket_client($address, $errorCode, $errorMessage, $timeoutSeconds);
        } finally {
            \restore_error_handler();
        }

        if (!\is_resource($stream)) {
            return null;
        }

        \stream_set_timeout($stream, $timeoutSeconds);

        return new self($stream);
    }

    public function send(string $bytes): bool
    {
        \set_error_handler(static fn (): bool => true);

        try {
            $written = 0;
            $length = \strlen($bytes);

            while ($written < $length) {
                $count = \fwrite($this->stream, \substr($bytes, $written));

                if (false === $count || 0 === $count) {
                    return false;
                }

                $written += $count;
            }

            return true;
        } finally {
            \restore_error_handler();
        }
    }

    /**
     * Exactly `$length` bytes, or null when the peer closed first or `$waitSeconds` passed.
     */
    public function receive(int $length, int $waitSeconds): ?string
    {
        $deadline = \hrtime(true) + $waitSeconds * 1_000_000_000;
        $received = '';

        \set_error_handler(static fn (): bool => true);

        try {
            while (\strlen($received) < $length) {
                $remaining = (int) \ceil(($deadline - \hrtime(true)) / 1_000_000_000);

                if ($remaining <= 0 || !\is_resource($this->stream)) {
                    return null;
                }

                \stream_set_timeout($this->stream, $remaining);
                $chunk = \fread($this->stream, \max(1, \min(65_536, $length - \strlen($received))));

                if (!\is_string($chunk) || ('' === $chunk && \feof($this->stream))) {
                    return null;
                }

                $received .= $chunk;
            }

            return $received;
        } finally {
            \restore_error_handler();
        }
    }

    public function close(): void
    {
        if (\is_resource($this->stream)) {
            \fclose($this->stream);
        }
    }
}

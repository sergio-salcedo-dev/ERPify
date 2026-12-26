<?php

declare(strict_types=1);

namespace Erpify\Shared\Http\Infrastructure\Upload;

use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Erpify\Shared\Http\Infrastructure\InterruptedRequestBody;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Throwable;

/**
 * Destroys the server's plaintext copy of a raw-body upload's body before its response leaves, whatever that
 * response is: stored, refused by the processor, or refused before anything read the body (an anonymous 401, a 403,
 * a 404, a refused length).
 *
 * The body is read to its end here rather than left to the server: a request ending with its body unread has the rest
 * consumed after the application returns and cached into the same spool, where nothing in the application can reach
 * it any more. Reading it re-reads the cached part from the start and takes the rest, so the hash and count identify
 * the spool exactly; {@see PhpUploadBodySpool} then destroys it. Last of the response listeners, so nothing after it
 * reads the body again.
 *
 * The rest of the body arrives at the client's pace, so the drain stops at its own deadline, and the time limit is
 * armed to outlast it by {@see RequestTimeLimit::BODY_READ_MARGIN_SECONDS} and re-armed with what is left at every
 * chunk: a refused body read under whatever limit was armed before would end in a fatal error, turning the answer into
 * a 500 and keeping the spool. Past the deadline it stops reading, and a spool read only in part is matched on the
 * prefix that was read.
 *
 * A refusal is armed as soon as it is thrown too, ahead of Sentry's listener (priority 128): describing the request, that
 * one reads the whole body, at the client's pace and under whatever limit it finds, before any response exists.
 *
 * A body the client stopped sending throws from the read, and nothing is left to destroy: the server empties its spool
 * before it raises. Any other failed read is logged and its spool left. No throw may leave this listener, because the
 * kernel swallows an exception from the response phase of an error response and then never dispatches
 * `kernel.finish_request`, which is where the firewall lets go of the request: every refused upload whose drain failed
 * would stay in the worker's memory.
 */
final readonly class DiscardRawBodySpoolListener
{
    /** Ahead of Sentry's own exception listener. */
    public const int REFUSAL_PRIORITY = 256;

    private const int READ_CHUNK_BYTES = 1_048_576;

    /** The time limit once the body is drained: room to match a spool and for the listeners that run after. */
    private const int AFTER_DRAIN_SECONDS = 60;

    /** Longest the drain waits for the rest of a body that is no longer wanted. */
    private const int DRAIN_DEADLINE_SECONDS = 120;

    /**
     * @param string $input where the request body is read from; the SAPI's own stream in production, a file in a test
     */
    public function __construct(
        private PhpUploadBodySpool $spool,
        private RequestTimeLimit $timeLimit,
        private string $input = 'php://input',
    ) {
    }

    #[AsEventListener(event: KernelEvents::EXCEPTION, priority: self::REFUSAL_PRIORITY)]
    public function onException(ExceptionEvent $event): void
    {
        if ($event->isMainRequest() && true === $event->getRequest()->attributes->get(RawBodyRoute::ATTRIBUTE)) {
            $this->timeLimit->arm(self::DRAIN_DEADLINE_SECONDS + RequestTimeLimit::BODY_READ_MARGIN_SECONDS);
        }
    }

    #[AsEventListener(event: KernelEvents::RESPONSE, priority: -4096)]
    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest() || true !== $event->getRequest()->attributes->get(RawBodyRoute::ATTRIBUTE)) {
            return;
        }

        $body = \fopen($this->input, 'r');

        if (false !== $body) {
            $this->drain($body);
        }
    }

    /**
     * @param resource $body
     */
    private function drain(mixed $body): void
    {
        $hash = \hash_init('sha256');
        $head = '';
        $bytes = 0;
        $deadline = \hrtime(true) / 1e9 + self::DRAIN_DEADLINE_SECONDS;

        try {
            while (!\feof($body)) {
                $left = (int) \ceil($deadline - \hrtime(true) / 1e9);

                if ($left <= 0) {
                    break;
                }

                $this->timeLimit->arm($left + RequestTimeLimit::BODY_READ_MARGIN_SECONDS);
                $chunk = \fread($body, self::READ_CHUNK_BYTES);

                if (false === $chunk || '' === $chunk) {
                    break;
                }

                \hash_update($hash, $chunk);
                $bytes += \strlen($chunk);

                if (\strlen($head) < PhpUploadBodySpool::HEAD_BYTES) {
                    $head .= \substr($chunk, 0, PhpUploadBodySpool::HEAD_BYTES - \strlen($head));
                }
            }
        } catch (Throwable $throwable) {
            if (!InterruptedRequestBody::classify($throwable) instanceof DomainException) {
                $this->spool->leaveUnread($throwable);
            }

            return;
        } finally {
            \fclose($body);
            $this->timeLimit->arm(self::AFTER_DRAIN_SECONDS);
        }

        $this->spool->discard($bytes, \hash_final($hash), \hash('sha256', $head));
    }
}

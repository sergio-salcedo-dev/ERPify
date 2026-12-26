<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Infrastructure\Http;

use Erpify\Documents\Document\Application\Upload\UploadTimeBudget;
use Erpify\Documents\Document\Domain\UploadLimits;
use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Erpify\Shared\Http\Infrastructure\InterruptedRequestBody;
use Erpify\Shared\Http\Infrastructure\Upload\PhpUploadBodySpool;
use Erpify\Shared\Http\Infrastructure\Upload\RequestTimeLimit;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Throwable;

/**
 * Destroys the server's plaintext copy of an evidence PUT's body before its response leaves, whatever that response
 * is: filed, aborted, or refused before anything read the body (an anonymous 401, a 403, a 410, a refused length).
 *
 * The body is read to its end here rather than left to the server: a request ending with its body unread has the
 * rest consumed after the application returns and cached into the same spool (measured — a refused PUT's response
 * waits for the whole body and leaves a spool of it), where nothing in the application can reach it any more.
 * Reading it here re-reads the cached part from the start and takes the rest, so the hash and count identify the
 * spool exactly; {@see PhpUploadBodySpool} then destroys it. Last of the response listeners, so nothing after it
 * reads the body again.
 *
 * The rest of the body arrives at the client's pace, so the drain arms its own time budget — the upload deadline
 * for the largest original — and re-arms it with what is left at every chunk: a refused or aborted body read under
 * whatever limit was armed before would end in a fatal error, turning the answer into a 500 and keeping the spool.
 * Past that deadline it stops reading, and a spool read only in part is matched on the prefix that was read. Once
 * the drain ends the limit is re-armed to {@see AFTER_DRAIN_SECONDS}, for the matching and for every listener after
 * this one, instead of being left at whatever the last chunk armed.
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
final readonly class DiscardUploadSpoolListener
{
    /** Ahead of Sentry's own exception listener. */
    public const int REFUSAL_PRIORITY = 256;

    private const int READ_CHUNK_BYTES = 1_048_576;

    /** The time limit once the body is drained: room to match a spool and for the listeners that run after. */
    private const int AFTER_DRAIN_SECONDS = 60;

    /**
     * @param string $input where the request body is read from; the SAPI's own stream in production, another in a test
     */
    public function __construct(
        private PhpUploadBodySpool $spool,
        private UploadTimeBudget $timeBudget,
        private string $input = 'php://input',
    ) {
    }

    #[AsEventListener(event: KernelEvents::EXCEPTION, priority: self::REFUSAL_PRIORITY)]
    public function onException(ExceptionEvent $event): void
    {
        if ($event->isMainRequest() && UploadRoutes::CONTENT === $event->getRequest()->attributes->get('_route')) {
            $this->timeBudget->arm(
                UploadLimits::deadlineSecondsFor(UploadLimits::MAX_ORIGINAL_BYTES)
                + RequestTimeLimit::BODY_READ_MARGIN_SECONDS,
            );
        }
    }

    #[AsEventListener(event: KernelEvents::RESPONSE, priority: -4096)]
    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest() || UploadRoutes::CONTENT !== $event->getRequest()->attributes->get('_route')) {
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
        $deadline = \hrtime(true) / 1e9 + UploadLimits::deadlineSecondsFor(UploadLimits::MAX_ORIGINAL_BYTES);

        try {
            while (!\feof($body)) {
                $left = (int) \ceil($deadline - \hrtime(true) / 1e9);

                if ($left <= 0) {
                    break;
                }

                $this->timeBudget->arm($left + RequestTimeLimit::BODY_READ_MARGIN_SECONDS);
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
            $this->timeBudget->arm(self::AFTER_DRAIN_SECONDS);
        }

        $this->spool->discard($bytes, \hash_final($hash), \hash('sha256', $head));
    }
}

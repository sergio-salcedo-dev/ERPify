<?php

declare(strict_types=1);

namespace Erpify\Shared\Tenancy\Infrastructure\Messenger;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\Exception\RuntimeException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;

/**
 * How {@see RefuseTenantlessDeliveryMiddleware} turns a delivery down without losing the message.
 */
final class TenantlessRefusal
{
    public const int REPLAY_DELAY_MS = 60_000;

    private function __construct()
    {
    }

    public static function of(Envelope $envelope, string $reason): RuntimeException
    {
        return self::isReplay($envelope)
            ? new RecoverableMessageHandlingException($reason, retryDelay: self::REPLAY_DELAY_MS)
            : new UnrecoverableMessageHandlingException($reason);
    }

    /**
     * Whether the failure queue delivered it: the envelope then names the transport it failed on, and was
     * received from another. Every received stamp counts and not the last, because Messenger adds one naming the
     * original transport before this runs. A message re-dispatched to its own transport names none it failed on.
     */
    private static function isReplay(Envelope $envelope): bool
    {
        $failedOn = $envelope->last(SentToFailureTransportStamp::class)?->getOriginalReceiverName();

        return null !== $failedOn && \array_any(
            $envelope->all(ReceivedStamp::class),
            static fn (ReceivedStamp $received): bool => $received->getTransportName() !== $failedOn,
        );
    }
}

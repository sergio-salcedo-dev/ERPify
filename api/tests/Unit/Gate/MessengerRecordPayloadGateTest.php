<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\Failure\FailureMessageDispatcher;
use Symfony\Component\Messenger\Middleware\LoggingMiddleware;
use Symfony\Component\Messenger\Transport\Sync\SyncTransport;

/**
 * Every `messenger` record that can flush prod's buffered handler holds the message OBJECT in hand and writes
 * only its class name. A bump that added the payload back would put a queued aggregate id — and, for an event
 * about a person, the personal datum itself — into a sink rotated by volume alone, with no TTL and no owner
 * of erasure, with every other gate green. The levels each emitter activates at are pinned beside it, in
 * {@see BufferedChannelAmplificationGateTest}.
 *
 * Each context is pinned as a WHOLE literal, never as a denylist of spellings: naming two payload spellings
 * was measured useless, because adding `'payload' => $message` to the same array left it green, and a denylist
 * can only ever refuse what somebody thought of.
 *
 * **What a green does not prove.** That the throwable each record also carries is harmless — its message is
 * the residual `error` and `exception` carry on any channel — and nothing about a context built anywhere but
 * in the literal pinned here.
 *
 * @internal
 */
#[CoversNothing]
final class MessengerRecordPayloadGateTest extends TestCase
{
    /**
     * The retry listener builds its one context as an array literal whose whole body is pinned, so a key added
     * to it reds here.
     */
    #[Test]
    public function theRetryListenerRecordCarriesTheMessageClassAndNotItsPayload(): void
    {
        $source = $this->sourceOf(SendFailedMessageForRetryListener::class);

        $this->assertStringContainsString(
            "'class' => \$message::class",
            $source,
            'the retry listener no longer identifies the message by class name — read what it writes instead',
        );

        $matched = \preg_match('/\$context = \[(?<body>.*?)\];/s', $source, $captured);

        $this->assertSame(1, $matched, 'the retry listener no longer builds its context as one array literal');

        $this->assertSame(
            "'class' => \$message::class, 'message_id' => \$envelope->last(TransportMessageIdStamp::class)?->getId(),",
            \preg_replace('/\s+/', ' ', \trim($captured['body'])),
            "the retry listener's log context changed. It is an activating record on the `messenger` "
            . 'channel, so read every key it now carries: for an event about a person the aggregate id IS '
            . 'the personal datum, and the payload must not be among them.',
        );
    }

    /**
     * @param class-string $emitter
     * @param list<string> $literals
     */
    #[Test]
    #[DataProvider('provideEveryOtherEmitterCarriesTheMessageClassAndNotItsPayloadCases')]
    public function everyOtherEmitterCarriesTheMessageClassAndNotItsPayload(string $emitter, array $literals): void
    {
        $source = \preg_replace('/\s+/', ' ', $this->sourceOf($emitter));
        $this->assertIsString($source);

        foreach ($literals as $literal) {
            $this->assertStringContainsString(
                $literal,
                $source,
                \sprintf(
                    "%s's log context changed. It holds the message object, so read every key it now carries: "
                    . 'for an event about a person the aggregate id IS the personal datum, and the payload '
                    . 'must not be among them.',
                    $emitter,
                ),
            );
        }
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function provideEveryOtherEmitterCarriesTheMessageClassAndNotItsPayloadCases(): iterable
    {
        yield LoggingMiddleware::class => [
            LoggingMiddleware::class,
            [
                "\$context = [ 'class' => get_debug_type(\$envelope->getMessage()), ];",
                "\$context = [ ...\$context, 'duration_ms' => (int) round((\$endTime - \$startTime) * 1000), "
                . "'memory_usage' => \$memoryResolver() - \$startMemory, ];",
            ],
        ];

        yield FailureMessageDispatcher::class => [
            FailureMessageDispatcher::class,
            [
                "\$context = ['class' => \$failedEnvelope->getMessage()::class, "
                . "'failure_class' => \$envelope->getMessage()::class];",
            ],
        ];

        yield SyncTransport::class => [
            SyncTransport::class,
            ["\$context = ['class' => \$envelope->getMessage()::class];"],
        ];
    }

    /**
     * @param class-string $class
     */
    private function sourceOf(string $class): string
    {
        $file = (new ReflectionClass($class))->getFileName();
        $this->assertIsString($file, \sprintf('%s has no file to read', $class));

        $source = \file_get_contents($file);
        $this->assertIsString($source, \sprintf('%s could not be read', $class));

        return $source;
    }
}

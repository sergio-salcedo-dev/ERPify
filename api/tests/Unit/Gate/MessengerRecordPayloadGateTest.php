<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\Execution\ParallelExecutionStrategy;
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
     * Every logger call of these emitters is pinned whole, with the context it passes. Pinning only the literal
     * that opens the context would leave a key appended further down (`$context + [..., 'payload' => ...]`, or
     * `$context['payload'] = ...` before the call) invisible; pinning the calls as a SET also refuses one added.
     *
     * @param class-string $emitter
     * @param list<string> $calls
     */
    #[Test]
    #[DataProvider('provideEveryOtherEmitterCarriesTheMessageClassAndNotItsPayloadCases')]
    public function everyOtherEmitterCarriesTheMessageClassAndNotItsPayload(string $emitter, array $calls): void
    {
        $source = \preg_replace('/\s+/', ' ', $this->sourceOf($emitter));
        $this->assertIsString($source);

        $found = [];
        \preg_match_all('/\$(?:this->)?logger\??->\w+\(.*?\);/', $source, $found);

        $this->assertSame(
            $calls,
            $found[0],
            \sprintf(
                "%s's log calls changed. It holds the message object, so read every key its context now carries: "
                . 'for an event about a person the aggregate id IS the personal datum, and the payload '
                . 'must not be among them.',
                $emitter,
            ),
        );
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function provideEveryOtherEmitterCarriesTheMessageClassAndNotItsPayloadCases(): iterable
    {
        $thrown = "\$context + ['retryCount' => \$retryCount, 'error' => \$e->getMessage(), 'exception' => \$e]);";

        yield LoggingMiddleware::class => [
            LoggingMiddleware::class,
            [
                "\$this->logger->error('Unable to handle \"{class}\" message.', \$context);",
                "\$this->logger->info('\"{class}\" message sent to transport.', \$context);",
                "\$this->logger->info('\"{class}\" message successfully handled.', \$context);",
            ],
        ];

        yield FailureMessageDispatcher::class => [
            FailureMessageDispatcher::class,
            [
                "\$logger?->info('Dispatching {failure_class} because message {class} failed.', \$context);",
                "\$logger?->error('Failed dispatching {failure_class} after message {class} failed.', "
                . "\$context + ['exception' => \$e]);",
            ],
        ];

        yield ParallelExecutionStrategy::class => [
            ParallelExecutionStrategy::class,
            [
                "\$this->logger?->error('A parallel worker failed: {error}', "
                . "['error' => \$e->getMessage(), 'exception' => \$e]);",
            ],
        ];

        yield SyncTransport::class => [
            SyncTransport::class,
            [
                "\$this->logger?->warning('Error thrown while handling message {class}. Retrying #{retryCount} "
                . "immediately. Error: \"{error}\"', " . $thrown,
                "\$this->logger?->critical('Error thrown while handling message {class}. Dispatching its failure "
                . "message after {retryCount} retries. Error: \"{error}\"', " . $thrown,
                "\$this->logger?->critical('Error thrown while handling message {class}. Sending to the failure "
                . "transport after {retryCount} retries. Error: \"{error}\"', " . $thrown,
            ],
        ];
    }

    /**
     * The framework tags these two middleware onto the channel whether or not a bus runs them, and the levels
     * pinned in {@see BufferedChannelAmplificationGateTest} are read off the vendor source, so a bus that starts
     * running one is invisible there. The declared configuration is read here as text: a name in it is refused.
     */
    #[Test]
    public function noDeclaredBusRunsTheLoggingOrInboxMiddleware(): void
    {
        $root = \dirname(__DIR__, 3) . '/config';
        $names = ['LoggingMiddleware', 'InboxMiddleware', 'messenger.middleware.logging', 'messenger.middleware.inbox'];
        $hits = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if (!$file instanceof SplFileInfo || !\in_array($file->getExtension(), ['yaml', 'yml', 'php'], true)) {
                continue;
            }

            $contents = \file_get_contents($file->getPathname());
            $this->assertIsString($contents);

            foreach ($names as $name) {
                if (\str_contains($contents, $name)) {
                    $hits[] = \substr($file->getPathname(), \strlen($root) + 1) . ' names ' . $name;
                }
            }
        }

        $this->assertSame(
            [],
            $hits,
            'a bus now runs a middleware that logs at ERROR on every failed handler, which flushes the buffered '
            . 'handler each time. Read what it carries and pin it in BufferedChannelAmplificationGateTest first.',
        );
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

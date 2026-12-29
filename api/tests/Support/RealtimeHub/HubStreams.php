<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\RealtimeHub;

use CurlHandle;
use CurlMultiHandle;
use RuntimeException;

/** Event streams held open side by side, each by a name, with what each has received so far. */
final class HubStreams
{
    private const float SECONDS_TO_ARRIVE = 10.0;

    /** Longer than the hub takes to hand one update to every stream: the same loop feeds them all. */
    private const float SECONDS_OF_SILENCE = 0.5;

    private readonly CurlMultiHandle $loop;

    /** @var array<string, CurlHandle> */
    private array $streams = [];

    /** @var array<int, string> by the id of the stream */
    private array $received = [];

    /** @param non-empty-string $hub */
    public function __construct(private readonly string $hub)
    {
        $this->loop = \curl_multi_init();
    }

    /**
     * @param list<string> $topics as they are to arrive at the hub, one URL-encoding applied
     */
    public function open(string $name, array $topics, ?string $cookie, string $history = ''): void
    {
        $query = \array_map(static fn (string $topic): string => 'topic=' . \rawurlencode($topic), $topics);

        if ('' !== $history) {
            $query[] = 'lastEventID=' . \rawurlencode($history);
        }

        $stream = \curl_init($this->hub . '?' . \implode('&', $query));

        if (false === $stream) {
            throw new RuntimeException('No stream.');
        }

        \curl_setopt_array($stream, [
            CURLOPT_HTTPHEADER => null === $cookie ? [] : ['Cookie: mercureAuthorization=' . $cookie],
            CURLOPT_WRITEFUNCTION => function (CurlHandle $handle, string $bytes): int {
                $stream = \spl_object_id($handle);
                $this->received[$stream] = ($this->received[$stream] ?? '') . $bytes;

                return \strlen($bytes);
            },
        ]);
        \curl_multi_add_handle($this->loop, $stream);
        $this->streams[$name] = $stream;
    }

    /** @return array<string, int> the status each was answered with, once every one was */
    public function statuses(): array
    {
        $this->pumpUntil(fn (): bool => !\in_array(0, $this->answered(), true));

        return $this->answered();
    }

    /**
     * What each has received, once the one named has received this many and nothing else arrives.
     *
     * @return array<string, list<string>> the data of each update
     */
    public function received(string $awaited, int $updates): array
    {
        $this->pumpUntil(fn (): bool => \count($this->updates($awaited)) >= $updates);
        $silentAt = \microtime(true) + self::SECONDS_OF_SILENCE;
        $this->pumpUntil(static fn (): bool => \microtime(true) >= $silentAt);
        $all = [];

        foreach (\array_keys($this->streams) as $name) {
            $all[$name] = $this->updates($name);
        }

        return $all;
    }

    /** Whether the hub ends the stream while this waits. */
    public function ends(string $name): bool
    {
        $stream = $this->streams[$name] ?? null;
        $ended = false;
        $this->pumpUntil(function () use ($stream, &$ended): bool {
            while (false !== ($message = \curl_multi_info_read($this->loop))) {
                $ended = $ended || ($message['handle'] ?? null) === $stream;
            }

            return $ended;
        });

        return $ended;
    }

    public function close(): void
    {
        foreach ($this->streams as $stream) {
            \curl_multi_remove_handle($this->loop, $stream);
        }

        $this->streams = [];
    }

    /** @return array<string, int> */
    private function answered(): array
    {
        return \array_map(
            static fn (CurlHandle $stream): int => \curl_getinfo($stream, CURLINFO_RESPONSE_CODE),
            $this->streams,
        );
    }

    /** @return list<string> */
    private function updates(string $name): array
    {
        $stream = $this->streams[$name] ?? throw new RuntimeException(\sprintf('No stream is called "%s".', $name));
        \preg_match_all('/^data: (.*)$/m', $this->received[\spl_object_id($stream)] ?? '', $found);

        return $found[1];
    }

    /** @param callable(): bool $done */
    private function pumpUntil(callable $done): void
    {
        $giveUpAt = \microtime(true) + self::SECONDS_TO_ARRIVE;

        while (!$done() && \microtime(true) < $giveUpAt) {
            \curl_multi_exec($this->loop, $open);

            if (0 === $open) {
                return;
            }

            \curl_multi_select($this->loop, 0.05);
        }
    }
}

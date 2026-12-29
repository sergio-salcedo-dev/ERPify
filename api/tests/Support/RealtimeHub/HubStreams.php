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

    /** @var array<string, string> */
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

        $this->received[$name] = '';
        \curl_setopt_array($stream, [
            CURLOPT_HTTPHEADER => null === $cookie ? [] : ['Cookie: mercureAuthorization=' . $cookie],
            CURLOPT_PRIVATE => $name,
            CURLOPT_WRITEFUNCTION => function (CurlHandle $handle, string $bytes): int {
                $this->received[(string) \curl_getinfo($handle, CURLINFO_PRIVATE)] .= $bytes;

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
        \preg_match_all('/^data: (.*)$/m', $this->received[$name] ?? '', $found);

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

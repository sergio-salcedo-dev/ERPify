<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate\TenantIsolation;

use Erpify\Shared\Search\Infrastructure\Persistence\Keyset\CursorCodec;
use Erpify\Shared\Uuid\Domain\Uuid;
use ReflectionMethod;
use Symfony\Component\BrowserKit\Response;
use Throwable;

/**
 * What a client received, in the two forms a probe reads: every byte of it, sealed values opened, to look for what
 * belongs to somebody else; and what is left once the parts that differ between two identical requests are put
 * aside, to tell whether two refusals can be told apart.
 *
 * @internal
 */
final readonly class WireAnswer
{
    /** Minted per answer, or the clock. */
    private const array PER_OCCURRENCE_HEADERS = [
        'date',
        'expires',
        'ratelimit-remaining',
        'ratelimit-reset',
        'set-cookie',
        'x-correlation-id',
        'x-debug-token',
        'x-ratelimit-remaining',
        'x-ratelimit-reset',
    ];

    /** `debug` names the cause and production leaves it out; the other two are minted per answer. */
    private const array PER_OCCURRENCE_MEMBERS = ['debug' => 0, 'instance' => 0, 'correlation-id' => 0];

    private const string SEALED = '/[A-Za-z0-9_-]{24,}/';

    public int $status;

    private string $body;

    /** @var array<string, list<string>> */
    private array $headers;

    private string $everything;

    public function __construct(Response $response, CursorCodec $cursors)
    {
        $this->status = $response->getStatusCode();
        $this->body = $response->getContent();
        $headers = [];

        foreach ($response->getHeaders() as $name => $values) {
            $headers[\strtolower((string) $name)] = \array_values(\array_filter((array) $values, \is_string(...)));
        }

        \ksort($headers);
        $this->headers = $headers;
        $received = \json_encode($headers, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n" . $this->body;
        $this->everything = $received . "\n" . self::opened($received, $cursors);
    }

    public function succeeded(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /**
     * @return array<array-key, mixed>
     */
    public function json(): array
    {
        $decoded = \json_decode($this->body, true);

        return \is_array($decoded) ? $decoded : [];
    }

    public function body(): string
    {
        return $this->body;
    }

    /**
     * Headers, body and what every sealed value among them says.
     */
    public function everything(): string
    {
        return $this->everything;
    }

    /**
     * @param array<string, string> $sentinels by what each one is
     * @param string                $sent      the value the request itself named, which an answer may echo
     *
     * @return list<string> the names of those the answer carries
     */
    public function carries(array $sentinels, string $sent = ''): array
    {
        $everything = '' === $sent ? $this->everything : \str_ireplace($sent, '', $this->everything);

        return \array_keys(\array_filter(
            $sentinels,
            static fn (string $value): bool => false !== \stripos($everything, $value),
        ));
    }

    public function shows(string $value): bool
    {
        return [] !== $this->carries(['value' => $value]);
    }

    /**
     * The answer to a request naming `$sent`, comparable with the answer to the same request naming something else.
     */
    public function comparable(string $sent): string
    {
        $body = $this->json();
        $comparable = [
            'status' => $this->status,
            'headers' => \array_diff_key($this->headers, \array_flip(self::PER_OCCURRENCE_HEADERS)),
            'body' => [] === $body ? $this->body : \array_diff_key($body, self::PER_OCCURRENCE_MEMBERS),
        ];

        return \str_ireplace(
            $sent,
            '<sent>',
            \json_encode($comparable, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
        );
    }

    /**
     * A keyset cursor is sealed and a realtime cookie is encoded, so a value inside either is invisible to a search
     * over what was received. Whatever run of characters could be one is opened.
     */
    private static function opened(string $received, CursorCodec $cursors): string
    {
        \preg_match_all(self::SEALED, $received, $runs);
        $open = new ReflectionMethod($cursors, 'open');
        $opened = [];

        foreach (\array_unique($runs[0]) as $run) {
            if (Uuid::isValid($run)) {
                continue;
            }

            try {
                $opened[] = $open->invoke($cursors, $run);
            } catch (Throwable) {
                $opened[] = \base64_decode(\strtr($run, '-_', '+/'), true);
            }
        }

        return \implode("\n", \array_filter($opened, \is_string(...)));
    }
}

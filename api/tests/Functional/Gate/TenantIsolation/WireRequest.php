<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate\TenantIsolation;

/**
 * @internal
 */
final readonly class WireRequest
{
    public function __construct(
        public string $method,
        public string $uri,
        public ?string $content = null,
        public string $contentType = 'application/json',
    ) {
    }

    /**
     * @return list<string> what the payload says, longest first, so one value does not cut another
     */
    public function values(): array
    {
        $payload = \json_decode((string) $this->content, true);
        $values = \array_values(\array_filter(\is_array($payload) ? $payload : [], \is_string(...)));
        \usort($values, static fn (string $one, string $other): int => \strlen($other) <=> \strlen($one));

        return $values;
    }

    /**
     * A lookup sent by POST keeps its value out of the URL and writes nothing.
     */
    public function writes(): bool
    {
        return 'GET' !== $this->method && !\str_ends_with($this->uri, '/iban-lookup');
    }
}

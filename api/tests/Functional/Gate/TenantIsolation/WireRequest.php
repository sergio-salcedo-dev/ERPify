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

    public function writes(): bool
    {
        return 'GET' !== $this->method;
    }
}

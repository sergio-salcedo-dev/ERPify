<?php

declare(strict_types=1);

namespace Erpify\Shared\Monitoring\Application\Resource;

/**
 * Wire contract of a health probe, whichever context answers it: `ok` or `error`, the name of what was probed, and
 * the instant of the answer as a pre-formatted ATOM string.
 */
final readonly class HealthResource
{
    public function __construct(
        public string $status,
        public string $service,
        public string $datetime,
    ) {
    }
}

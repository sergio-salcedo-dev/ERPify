<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Correlation\Fixtures;

/**
 * A message with nothing in it but the name of the step it stands for, so a case can tell the deliveries
 * it recorded apart.
 *
 * @internal
 */
final readonly class CorrelationProbeMessage
{
    public function __construct(public string $step = 'cause')
    {
    }
}

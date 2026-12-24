<?php

declare(strict_types=1);

namespace Erpify\Tests\Double\Correlation;

use Erpify\Shared\Correlation\Application\CorrelationContext;
use Override;

/**
 * A {@see CorrelationContext} answering one given id, for a subject whose behaviour is what it does with
 * the id rather than where the id comes from.
 */
final readonly class FixedCorrelationContext implements CorrelationContext
{
    public const string ID = '019877c2-1f3a-7b8c-8d2e-1a2b3c4d5e6f';

    public function __construct(private string $correlationId = self::ID)
    {
    }

    #[Override]
    public function current(): string
    {
        return $this->correlationId;
    }
}

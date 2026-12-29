<?php

declare(strict_types=1);

namespace Erpify\Tests\Double\Realtime;

use Erpify\Shared\Realtime\Domain\RealtimeTopic;
use Erpify\Shared\Realtime\Infrastructure\RealtimeFeed;
use Override;

final readonly class FixedRealtimeFeed implements RealtimeFeed
{
    /** @param non-empty-array<string, string> $names */
    public function __construct(private string $permission, private array $names)
    {
    }

    #[Override]
    public function permission(): string
    {
        return $this->permission;
    }

    #[Override]
    public function topics(): array
    {
        return \array_map(RealtimeTopic::named(...), $this->names);
    }
}

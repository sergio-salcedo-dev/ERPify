<?php

declare(strict_types=1);

namespace Erpify\Tests\Double\Http;

use Erpify\Shared\Http\Infrastructure\Upload\RequestTimeLimit;
use Override;

final class RecordingTimeLimit implements RequestTimeLimit
{
    /** @var list<int> */
    private array $armed = [];

    public int $restored = 0;

    #[Override]
    public function arm(int $seconds): void
    {
        $this->armed[] = $seconds;
    }

    #[Override]
    public function restore(): void
    {
        ++$this->restored;
    }

    /**
     * @return list<int>
     */
    public function armed(): array
    {
        return $this->armed;
    }
}

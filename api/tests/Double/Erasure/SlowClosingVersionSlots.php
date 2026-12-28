<?php

declare(strict_types=1);

namespace Erpify\Tests\Double\Erasure;

use Erpify\Documents\Document\Domain\Versioning\DocumentVersionSlots;
use Erpify\Tests\Double\Clock\PassingTime;
use Override;

/**
 * The real version slots behind a closing that waits: every closing takes `$seconds` on the application's clock, as one
 * does that meets a take holding the series row.
 */
final readonly class SlowClosingVersionSlots implements DocumentVersionSlots
{
    public function __construct(
        private DocumentVersionSlots $slots,
        private int $seconds,
    ) {
    }

    #[Override]
    public function lockSeries(string $seriesId): bool
    {
        return $this->slots->lockSeries($seriesId);
    }

    #[Override]
    public function closeSeries(string $seriesId): bool
    {
        PassingTime::by($this->seconds);

        return $this->slots->closeSeries($seriesId);
    }

    #[Override]
    public function reopenSeries(string $seriesId): void
    {
        $this->slots->reopenSeries($seriesId);
    }

    #[Override]
    public function isSlotHeld(string $predecessorId, ?string $exceptId = null): bool
    {
        return $this->slots->isSlotHeld($predecessorId, $exceptId);
    }

    #[Override]
    public function isSeriesClosed(string $seriesId): bool
    {
        return $this->slots->isSeriesClosed($seriesId);
    }
}

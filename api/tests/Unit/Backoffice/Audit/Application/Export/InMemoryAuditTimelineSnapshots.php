<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Backoffice\Audit\Application\Export;

use Closure;
use Erpify\Backoffice\Audit\Domain\AuditTimelineEntry;
use Erpify\Backoffice\Audit\Domain\Repository\AuditTimelineSnapshot;
use Erpify\Backoffice\Audit\Domain\Repository\AuditTimelineSnapshots;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Override;

/**
 * One snapshot over a scripted walk, counting how often it is walked and closed. The walk receives its own
 * ordinal, so a script can fail on the second one only.
 *
 * @internal
 */
final class InMemoryAuditTimelineSnapshots implements AuditTimelineSnapshots, AuditTimelineSnapshot
{
    public ?string $askedFor = null;

    public ?SearchCriteria $received = null;

    public ?string $openedBy = null;

    public int $walks = 0;

    public int $closed = 0;

    /**
     * @param Closure(int): iterable<AuditTimelineEntry> $walk
     */
    public function __construct(private readonly Closure $walk)
    {
    }

    public static function of(AuditTimelineEntry ...$entries): self
    {
        return new self(static fn (): array => \array_values($entries));
    }

    #[Override]
    public function open(string $organizationId, SearchCriteria $criteria, string $openedBy): AuditTimelineSnapshot
    {
        $this->askedFor = $organizationId;
        $this->received = $criteria;
        $this->openedBy = $openedBy;

        return $this;
    }

    #[Override]
    public function entries(): iterable
    {
        ++$this->walks;

        return ($this->walk)($this->walks);
    }

    #[Override]
    public function close(): void
    {
        ++$this->closed;
    }
}

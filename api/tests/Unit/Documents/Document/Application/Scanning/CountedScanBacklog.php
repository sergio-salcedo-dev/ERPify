<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Documents\Document\Application\Scanning;

use Erpify\Documents\Document\Domain\Scanning\DocumentScanBacklog;
use Override;

/**
 * A backlog of which only the size is known.
 *
 * @internal
 */
final class CountedScanBacklog implements DocumentScanBacklog
{
    public function __construct(public int $waiting)
    {
    }

    #[Override]
    public function dueCandidates(int $limit, array $exceptOrganizations = [], array $exceptDocuments = []): array
    {
        return [];
    }

    #[Override]
    public function expiredLeases(int $limit, ?string $afterId = null, array $exceptOrganizations = []): array
    {
        return [];
    }

    #[Override]
    public function cappedCandidates(int $limit, ?string $afterId = null, array $exceptOrganizations = []): array
    {
        return [];
    }

    #[Override]
    public function waitingForAScan(): int
    {
        return $this->waiting;
    }
}

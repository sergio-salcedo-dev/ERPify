<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Organization\Membership\Application;

use Erpify\Iam\Identity\Application\Directory\IdentitySummaries;
use Erpify\Iam\Identity\Application\Directory\IdentitySummary;
use Override;

/**
 * {@see IdentitySummaries} double answering for the identities it was given and recording every batch it was
 * asked, so a test can tell one call for the page from one call per row.
 *
 * @internal
 */
final class RecordingIdentitySummaries implements IdentitySummaries
{
    /** @var list<list<string>> */
    public array $batches = [];

    /** @var array<string, IdentitySummary> */
    private array $known = [];

    public function __construct(IdentitySummary ...$known)
    {
        foreach ($known as $summary) {
            $this->known[$summary->userId] = $summary;
        }
    }

    #[Override]
    public function forIds(array $userIds): array
    {
        $this->batches[] = $userIds;

        return \array_intersect_key($this->known, \array_flip($userIds));
    }
}

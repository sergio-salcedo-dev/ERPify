<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Backoffice\Bank\Application;

use Erpify\Backoffice\Bank\Domain\Repository\BankSearchRepository;
use Erpify\Shared\Search\Domain\Page;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Override;

/**
 * In-memory {@see BankSearchRepository} returning a prebuilt {@see Page}, so a test can drive the
 * read-side enrichment in {@see \Erpify\Backoffice\Bank\Application\BankSearcher} without a database.
 *
 * @internal
 */
final class InMemoryBankSearchRepository implements BankSearchRepository
{
    public ?string $askedFor = null;

    /**
     * @param Page<\Erpify\Backoffice\Bank\Domain\Entity\Bank> $page
     */
    public function __construct(private readonly Page $page)
    {
    }

    #[Override]
    public function search(string $organizationId, SearchCriteria $criteria): Page
    {
        $this->askedFor = $organizationId;

        return $this->page;
    }
}

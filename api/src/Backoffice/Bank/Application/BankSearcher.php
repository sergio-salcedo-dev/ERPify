<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Bank\Application;

use Erpify\Backoffice\Bank\Application\Query\SearchBanksQuery;
use Erpify\Backoffice\Bank\Domain\Repository\BankSearchRepository;
use Erpify\Shared\Search\Domain\Page;
use Erpify\Shared\Tenancy\Application\TenantContext;

/**
 * Read-side handler for {@see SearchBanksQuery} — the query counterpart of the
 * write-side {@see BankCreator}.
 */
final readonly class BankSearcher
{
    public function __construct(
        private BankSearchRepository $bankSearchRepository,
        private BankAccountCountEnricher $accountCountEnricher,
        private TenantContext $tenant,
    ) {
    }

    /**
     * @return Page<BankWithAccountCount>
     */
    public function search(SearchBanksQuery $query): Page
    {
        $organizationId = $this->tenant->organizationId();
        $page = $this->bankSearchRepository->search($organizationId, $query->criteria);

        return new Page(
            $this->accountCountEnricher->enrichAll($organizationId, $page->items),
            $page->hasNext,
            $page->hasPrev,
            $page->count,
            $page->nextCursor,
            $page->prevCursor,
        );
    }
}

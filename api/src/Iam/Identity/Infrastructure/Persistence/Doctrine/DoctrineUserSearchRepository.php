<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Domain\Projection\UserRow;
use Erpify\Iam\Identity\Domain\Repository\UserSearchRepository;
use Erpify\Shared\Search\Domain\FilterOperator;
use Erpify\Shared\Search\Domain\Page;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\DoctrineSearchEngine;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\FieldMapping;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\PaginatorConfig;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\SearchFieldMap;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\SortFieldMap;
use Erpify\Shared\Search\Infrastructure\Persistence\Keyset\WirePaginationPolicy;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * Read-path for the identity register, delegating ordering / keyset predicate / cursor encoding to the
 * shared {@see DoctrineSearchEngine} (the single runtime query-shaper). Its base query is a
 * `SELECT NEW UserRow(...)` projection over the view behind {@see OrganizationPerson} — single FROM, no JOIN — so the
 * engine's {@see \Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\RowUniquenessGuard} permits it. The view
 * gives one row per person and organization, and the predicate names the organization. The full `SELECT NEW` projection
 * (not `SELECT p, ...`) is what keeps keyset working: the cursor extractor reads sort values off each row
 * by bare property path, so the projection exposes `createdAt` / `updatedAt` as readable properties.
 *
 * The returned {@see Page} carries OPAQUE cursors materialized into links by the responder, never here.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[AsAlias(UserSearchRepository::class)]
final readonly class DoctrineUserSearchRepository implements UserSearchRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private DoctrineSearchEngine $searchEngine,
    ) {
    }

    #[Override]
    public function search(string $organizationId, SearchCriteria $criteria): Page
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select(UserRowSelect::from('p'))
            ->from(OrganizationPerson::class, 'p')
            ->where('p.organizationId = :organizationId')
            ->setParameter('organizationId', $organizationId)
        ;

        /** @var Page<UserRow> */
        return $this->searchEngine->paginate(
            $queryBuilder,
            $criteria,
            $this->searchFieldMap(),
            $this->sortFieldMap(),
            new PaginatorConfig($criteria->paginationMode, fetchJoinCollection: false),
            WirePaginationPolicy::wire(),
            $criteria->routingDirection,
        );
    }

    private function searchFieldMap(): SearchFieldMap
    {
        return new SearchFieldMap([
            // email is stored canonicalized (lower-cased): CONTAINS runs a case-insensitive
            // LOWER(...) LIKE, so the single search box matches regardless of the query's case.
            // Default operators: eq/contains — `In` is opt-in and this field does not ask for it.
            'email' => new FieldMapping('p.email'),
            // status is an enum-backed string column: exact eq/in only. CONTAINS is meaningless over a
            // closed lifecycle vocabulary (and would be a LIKE over the enum string), so it is excluded.
            // roles is deliberately ABSENT from this map — the register is not role-filterable (a JSONB
            // containment operator is out of scope), and the column is display-only on the wire.
            'status' => new FieldMapping(
                'p.status',
                operators: [FilterOperator::Eq, FilterOperator::In],
            ),
        ]);
    }

    private function sortFieldMap(): SortFieldMap
    {
        return new SortFieldMap([
            'email' => 'p.email',
            // Orders by the stored string — ACTIVE, DEACTIVATED, INVITED, REVOKED, SUSPENDED — which is
            // alphabetical, not the order of the lifecycle.
            'status' => 'p.status',
            'createdAt' => 'p.createdAt',
            'updatedAt' => 'p.updatedAt',
        ]);
    }
}

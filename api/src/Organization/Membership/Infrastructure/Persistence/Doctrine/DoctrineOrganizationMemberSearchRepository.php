<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Infrastructure\Persistence\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Organization\Membership\Domain\Repository\OrganizationMemberSearchRepository;
use Erpify\Shared\Search\Domain\Page;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\DoctrineSearchEngine;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\PaginatorConfig;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\SearchFieldMap;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\SortFieldMap;
use Erpify\Shared\Search\Infrastructure\Persistence\Keyset\WirePaginationPolicy;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * Read-path for one organization's memberships, delegating ordering / keyset predicate / cursor encoding to
 * the shared {@see DoctrineSearchEngine}. The base query selects this context's own aggregate and nothing
 * else — single FROM, no JOIN — scoped to the organization by a bound parameter; the identity each membership
 * binds is composed afterwards, by the use case, through the identity context's published port.
 *
 * It publishes no filter, and its one sort is the instant the membership was granted. Nothing this route
 * puts in a query string or in a cursor therefore names a person: the cursor carries that instant and the
 * membership's own id.
 */
#[AsAlias(OrganizationMemberSearchRepository::class)]
final readonly class DoctrineOrganizationMemberSearchRepository implements OrganizationMemberSearchRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private DoctrineSearchEngine $searchEngine,
    ) {
    }

    /**
     * @return Page<Membership>
     */
    #[Override]
    public function search(string $organizationId, SearchCriteria $criteria): Page
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('m')
            ->from(Membership::class, 'm')
            ->where('m.organizationId = :organizationId')
            ->setParameter('organizationId', $organizationId)
        ;

        /** @var Page<Membership> */
        return $this->searchEngine->paginate(
            $queryBuilder,
            $criteria,
            new SearchFieldMap([]),
            $this->sortFieldMap(),
            new PaginatorConfig($criteria->paginationMode, fetchJoinCollection: false),
            WirePaginationPolicy::wire(),
            $criteria->routingDirection,
        );
    }

    private function sortFieldMap(): SortFieldMap
    {
        return new SortFieldMap([
            'joinedAt' => 'm.createdAt',
        ]);
    }
}

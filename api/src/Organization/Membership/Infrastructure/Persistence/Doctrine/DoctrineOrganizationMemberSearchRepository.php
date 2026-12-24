<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Infrastructure\Persistence\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Expr\Join;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Organization\Membership\Domain\Projection\OrganizationMemberRow;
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
 * Read-path for one organization's members, delegating ordering / keyset predicate / cursor encoding to the
 * shared {@see DoctrineSearchEngine}. Its base query is a read-composition PROJECTION: a
 * `SELECT NEW OrganizationMemberRow(...)` over `Membership` JOINed to-one to the identity it binds, hydrating
 * each member's display data in the same query — never a per-row lookup. The {@see User} reference is a
 * published cross-context seam (registered in `.bounded-context-allowlist` + deptrac `skip_violations`); it
 * is confined to this adapter, and the row it fills names no type of the identity's context.
 *
 * The JOIN is to-one (`m.userId = u.id`, and `user_id` is UNIQUE) and keeps a single FROM root, so the
 * engine's {@see \Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\RowUniquenessGuard} permits it.
 * It is an INNER join: a membership whose identity is gone lists nobody, and such a row is an unreconciled
 * erasure for the privacy reconciler to report rather than a member to show.
 *
 * The field map is empty on purpose: the list publishes no filter. Looking a person up is the users
 * register's job, and a list with no filter cannot be made to carry an email address in a query string.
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
     * @return Page<OrganizationMemberRow>
     */
    #[Override]
    public function search(string $organizationId, SearchCriteria $criteria): Page
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select(\sprintf(
                'NEW %s(m.id, m.userId, u.email, u.roles, u.status, m.createdAt)',
                OrganizationMemberRow::class,
            ))
            ->from(Membership::class, 'm')
            ->join(User::class, 'u', Join::ON, 'm.userId = u.id')
            ->where('m.organizationId = :organizationId')
            ->setParameter('organizationId', $organizationId)
        ;

        /** @var Page<OrganizationMemberRow> */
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
            'email' => 'u.email',
            'joinedAt' => 'm.createdAt',
        ]);
    }
}

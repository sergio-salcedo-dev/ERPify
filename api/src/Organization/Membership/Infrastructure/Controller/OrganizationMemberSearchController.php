<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Infrastructure\Controller;

use Erpify\Organization\Membership\Application\OrganizationMemberSearcher;
use Erpify\Organization\Membership\Application\Query\SearchOrganizationMembersQuery;
use Erpify\Organization\Membership\Infrastructure\Http\OrganizationMemberResourceMapper;
use Erpify\Shared\Audit\Application\ActorContextFactory;
use Erpify\Shared\Audit\Domain\ActorType;
use Erpify\Shared\Search\Application\Http\SearchQuery;
use Erpify\Shared\Search\Infrastructure\Http\SearchResponder;
use JsonException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Serializer\Exception\ExceptionInterface;

/**
 * `GET /organization/members` — the members of the organization the caller belongs to, as a keyset page.
 * Gated by `users.read`, the permission that governs the users register: each row states a person's email,
 * roles and lifecycle state, so whoever may not read the register may not read this either. The organization
 * is decided by the caller's membership and never by the request.
 */
#[Route('/organization/members', name: self::ROUTE_NAME, methods: ['GET'])]
#[IsGranted('users.read')]
final readonly class OrganizationMemberSearchController
{
    public const string ROUTE_NAME = 'organization_member_search';

    public function __construct(
        private OrganizationMemberSearcher $memberSearcher,
        private OrganizationMemberResourceMapper $memberResourceMapper,
        private SearchResponder $searchResponder,
        private ActorContextFactory $actorContext,
    ) {
    }

    /**
     * @throws ExceptionInterface
     * @throws JsonException
     */
    public function __invoke(
        #[MapQueryString]
        SearchQuery $query = new SearchQuery(),
    ): Response {
        $actor = $this->actorContext->current();

        if (ActorType::USER !== $actor->type || null === $actor->actorId) {
            throw new AccessDeniedException();
        }

        return $this->searchResponder->respond(
            $this->memberResourceMapper->toPage(
                $this->memberSearcher->search(
                    new SearchOrganizationMembersQuery($actor->actorId, $query->toCriteria()),
                ),
            ),
            $query,
            self::ROUTE_NAME,
        );
    }
}

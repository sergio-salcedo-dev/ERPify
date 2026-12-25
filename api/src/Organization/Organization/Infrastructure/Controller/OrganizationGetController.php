<?php

declare(strict_types=1);

namespace Erpify\Organization\Organization\Infrastructure\Controller;

use Erpify\Organization\Organization\Application\OrganizationProfileFinder;
use Erpify\Organization\Organization\Infrastructure\Http\OrganizationResourceMapper;
use Erpify\Shared\Audit\Application\ActorContextFactory;
use Erpify\Shared\Audit\Domain\ActorType;
use Erpify\Shared\Http\Infrastructure\Responder\ResourceResponder;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Serializer\Exception\ExceptionInterface;

/**
 * `GET /organization` — the profile of the organization the caller belongs to, gated by `organization.read`.
 * The route takes no id: which organization is read is decided by the caller's membership, so there is no
 * identifier a caller could substitute to read another one. A caller with no membership answers 404
 * `organization-not-found`, carried by the RFC 9457 pipeline.
 */
#[Route('/organization', name: self::ROUTE_NAME, methods: ['GET'])]
#[IsGranted('organization.read')]
final readonly class OrganizationGetController
{
    public const string ROUTE_NAME = 'organization_get';

    public function __construct(
        private OrganizationProfileFinder $profileFinder,
        private OrganizationResourceMapper $resourceMapper,
        private ResourceResponder $resourceResponder,
        private ActorContextFactory $actorContext,
    ) {
    }

    /**
     * @throws ExceptionInterface
     */
    public function __invoke(): Response
    {
        $actor = $this->actorContext->current();

        if (ActorType::USER !== $actor->type || null === $actor->actorId) {
            throw new AccessDeniedException();
        }

        return $this->resourceResponder->respond(
            $this->resourceMapper->toResource(
                $this->profileFinder->ofMember($actor->actorId),
            ),
        );
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Frontoffice\Health\Infrastructure\Controller;

use DateTimeInterface;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Http\Infrastructure\Responder\ResourceResponder;
use Erpify\Shared\Monitoring\Application\Resource\HealthResource;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final readonly class HealthController
{
    public function __construct(
        private ResourceResponder $resourceResponder,
        private Clock $clock,
    ) {
    }

    #[Route('/health', name: 'frontoffice_health', methods: ['GET'])]
    public function __invoke(): Response
    {
        return $this->resourceResponder->respond(new HealthResource(
            'ok',
            'Front office',
            $this->clock->now()->format(DateTimeInterface::ATOM),
        ));
    }
}

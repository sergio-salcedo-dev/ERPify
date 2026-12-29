<?php

declare(strict_types=1);

namespace Erpify\Shared\Images\Application;

use Erpify\Shared\Images\Domain\DerivativeOrigin;
use Erpify\Shared\Images\Domain\OwnedOrigin;
use Erpify\Shared\Images\Domain\Repository\ImageRepository;
use Erpify\Shared\Images\Domain\Repository\ImagesOfEveryOrganization;
use Erpify\Shared\Tenancy\Application\TenantContext;

/**
 * What an owner may ask about the derivatives that carry its origins, without queueing anything: whether one origin
 * still holds any, and which of its origins images still derive from. Reads only; releasing is
 * {@see ReleaseDerivatives}' job, so a question asked on every tick costs a query and never a deletion request.
 */
final readonly class DerivativeOrigins
{
    public function __construct(
        private ImageRepository $imageRepository,
        private ImagesOfEveryOrganization $imagesOfEveryOrganization,
        private TenantContext $tenant,
    ) {
    }

    public function holdsAny(DerivativeOrigin $origin): bool
    {
        return [] !== $this->imageRepository->idsByOrigin($this->tenant->organizationId(), $origin, 1);
    }

    /**
     * Reads whoever the unit of work acts for, so only a worker or a command may ask.
     *
     * @return list<OwnedOrigin> the origins of type `$type` that images of any organization still derive from,
     *                           ascending after `$afterId`
     */
    public function ofType(string $type, int $limit, ?string $afterId = null): array
    {
        return $this->imagesOfEveryOrganization->originsOfType($type, $limit, $afterId);
    }
}

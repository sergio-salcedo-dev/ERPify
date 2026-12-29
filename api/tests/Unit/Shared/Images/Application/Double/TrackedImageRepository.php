<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Images\Application\Double;

use Erpify\Shared\Images\Domain\DerivativeOrigin;
use Erpify\Shared\Images\Domain\Entity\Image;
use Erpify\Shared\Images\Domain\ImageId;
use Erpify\Shared\Images\Domain\Repository\ImageRepository;
use Erpify\Tests\Unit\Shared\Images\Application\InMemoryImageRepository;
use Override;

/**
 * {@see InMemoryImageRepository} that notes which unit of work each save ran in, so a case can show the image row is
 * written by the upload unit and never inside the owner's.
 *
 * @internal
 */
final readonly class TrackedImageRepository implements ImageRepository
{
    public function __construct(
        public InMemoryImageRepository $rows,
        private RollbackingTransactionManager $transactions,
        public SavedInUnits $savedInUnits,
    ) {
    }

    #[Override]
    public function save(Image $image): void
    {
        $this->savedInUnits->units[] = $this->transactions->current;
        $this->rows->save($image);
    }

    #[Override]
    public function find(string $organizationId, ImageId $id): ?Image
    {
        return $this->rows->find($organizationId, $id);
    }

    #[Override]
    public function findOfNobody(ImageId $id): ?Image
    {
        return $this->rows->findOfNobody($id);
    }

    #[Override]
    public function findByOriginPart(string $organizationId, DerivativeOrigin $origin, int $part): ?Image
    {
        return $this->rows->findByOriginPart($organizationId, $origin, $part);
    }

    #[Override]
    public function idsByOrigin(
        string $organizationId,
        DerivativeOrigin $origin,
        int $limit,
        ?ImageId $after = null,
    ): array {
        return $this->rows->idsByOrigin($organizationId, $origin, $limit, $after);
    }
}

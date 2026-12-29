<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Images\Application;

use Erpify\Shared\Images\Domain\DerivativeOrigin;
use Erpify\Shared\Images\Domain\Entity\Image;
use Erpify\Shared\Images\Domain\ImageId;
use Erpify\Shared\Images\Domain\Repository\ImageRepository;
use Override;

/**
 * A repository whose write always fails, so a test can observe what the use case leaves behind when the
 * row cannot be written after the bytes already have been.
 *
 * @internal
 */
final class FailingImageRepository implements ImageRepository
{
    #[Override]
    public function save(Image $image): void
    {
        throw new StubPersistenceFailure('the row could not be written');
    }

    #[Override]
    public function find(string $organizationId, ImageId $id): ?Image
    {
        return null;
    }

    #[Override]
    public function findOfNobody(ImageId $id): ?Image
    {
        return null;
    }

    #[Override]
    public function findByOriginPart(string $organizationId, DerivativeOrigin $origin, int $part): ?Image
    {
        return null;
    }

    #[Override]
    public function idsByOrigin(
        string $organizationId,
        DerivativeOrigin $origin,
        int $limit,
        ?ImageId $after = null,
    ): array {
        return [];
    }
}

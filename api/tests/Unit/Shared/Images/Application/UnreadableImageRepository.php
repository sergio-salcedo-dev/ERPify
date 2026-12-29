<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Images\Application;

use Erpify\Shared\Images\Domain\DerivativeOrigin;
use Erpify\Shared\Images\Domain\Entity\Image;
use Erpify\Shared\Images\Domain\ImageId;
use Erpify\Shared\Images\Domain\OwnedOrigin;
use Erpify\Shared\Images\Domain\Repository\ImageRepository;
use Erpify\Shared\Images\Domain\Repository\ImagesOfEveryOrganization;
use LogicException;
use Override;

/**
 * A repository whose lookup fails, so a test can distinguish "the row is not there" from "I could not
 * read it" — the two the deletion path must never conflate.
 *
 * @internal
 */
final class UnreadableImageRepository implements ImageRepository, ImagesOfEveryOrganization
{
    #[Override]
    public function save(Image $image): void
    {
    }

    #[Override]
    public function find(string $organizationId, ImageId $id): ?Image
    {
        throw new StubPersistenceFailure('the row could not be read');
    }

    #[Override]
    public function findOfNobody(ImageId $id): ?Image
    {
        throw new StubPersistenceFailure('the row could not be read');
    }

    #[Override]
    public function findByOriginPart(string $organizationId, DerivativeOrigin $origin, int $part): ?Image
    {
        throw new StubPersistenceFailure('the rows could not be read');
    }

    #[Override]
    public function idsByOrigin(
        string $organizationId,
        DerivativeOrigin $origin,
        int $limit,
        ?ImageId $after = null,
    ): array {
        throw new StubPersistenceFailure('the rows could not be read');
    }

    #[Override]
    public function belongsToAnotherThan(string $organizationId, ImageId $id): bool
    {
        throw new StubPersistenceFailure('the row could not be read');
    }

    #[Override]
    public function remove(ImageId $id): void
    {
        throw new LogicException('Nothing is deleted once a read has failed.');
    }

    #[Override]
    public function originsOfType(string $type, int $limit, ?OwnedOrigin $after = null): array
    {
        throw new StubPersistenceFailure('the rows could not be read');
    }
}

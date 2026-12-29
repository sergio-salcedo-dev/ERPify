<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Images\Application;

use Erpify\Shared\Images\Domain\DerivativeOrigin;
use Erpify\Shared\Images\Domain\Entity\Image;
use Erpify\Shared\Images\Domain\ImageId;
use Erpify\Shared\Images\Domain\OwnedOrigin;
use Erpify\Shared\Images\Domain\Repository\ImageRepository;
use Erpify\Shared\Images\Domain\Repository\ImagesOfEveryOrganization;
use Erpify\Shared\Persistence\Domain\Exception\ConcurrentUniqueWrite;
use Override;

/**
 * A usable alternative implementation of both ports, honouring the same contract: identity is unique, a read answers
 * `null` only for a confirmed absence and names whose the image is, and `remove()` is idempotent.
 *
 * @internal
 */
final class InMemoryImageRepository implements ImageRepository, ImagesOfEveryOrganization
{
    /** @var array<string, Image> */
    public array $rows = [];

    #[Override]
    public function save(Image $image): void
    {
        if (isset($this->rows[$image->id()->toString()])) {
            throw ConcurrentUniqueWrite::onWrite('image');
        }

        $this->rows[$image->id()->toString()] = $image;
    }

    #[Override]
    public function find(string $organizationId, ImageId $id): ?Image
    {
        return $this->ownedBy($organizationId, $id);
    }

    #[Override]
    public function findOfNobody(ImageId $id): ?Image
    {
        return $this->ownedBy(null, $id);
    }

    #[Override]
    public function findByOriginPart(string $organizationId, DerivativeOrigin $origin, int $part): ?Image
    {
        foreach ($this->rows as $image) {
            $held = $image->origin();

            if (
                null !== $held
                && $image->organizationId() === $organizationId
                && $held->type === $origin->type
                && $held->id === $origin->id
                && $image->originPart() === $part
            ) {
                return $image;
            }
        }

        return null;
    }

    #[Override]
    public function idsByOrigin(
        string $organizationId,
        DerivativeOrigin $origin,
        int $limit,
        ?ImageId $after = null,
    ): array {
        $ids = [];

        foreach ($this->rows as $image) {
            $held = $image->origin();
            $id = $image->id()->toString();

            if (
                null !== $held
                && $image->organizationId() === $organizationId
                && $held->type === $origin->type
                && $held->id === $origin->id
                && (!$after instanceof ImageId || \strcmp($id, $after->toString()) > 0)
            ) {
                $ids[] = $id;
            }
        }

        \sort($ids);

        return \array_map(ImageId::fromString(...), \array_slice($ids, 0, $limit));
    }

    #[Override]
    public function belongsToAnotherThan(string $organizationId, ImageId $id): bool
    {
        $owner = ($this->rows[$id->toString()] ?? null)?->organizationId();

        return null !== $owner && $owner !== $organizationId;
    }

    #[Override]
    public function remove(ImageId $id): void
    {
        unset($this->rows[$id->toString()]);
    }

    #[Override]
    public function originsOfType(string $type, int $limit, ?OwnedOrigin $after = null): array
    {
        $origins = [];

        foreach ($this->rows as $image) {
            $origin = $image->origin();

            if (null !== $origin && $origin->type === $type) {
                $owned = new OwnedOrigin((string) $image->organizationId(), $origin->id);
                $origins[self::position($owned)] = $owned;
            }
        }

        \ksort($origins);
        $origins = \array_filter(
            $origins,
            static fn (string $position): bool => !$after instanceof OwnedOrigin
                || \strcmp($position, self::position($after)) > 0,
            ARRAY_FILTER_USE_KEY,
        );

        return \array_slice(\array_values($origins), 0, $limit);
    }

    private static function position(OwnedOrigin $origin): string
    {
        return $origin->id . ' ' . $origin->organizationId;
    }

    private function ownedBy(?string $organizationId, ImageId $id): ?Image
    {
        $image = $this->rows[$id->toString()] ?? null;

        return $image?->organizationId() === $organizationId ? $image : null;
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Shared\Images\Domain\Repository;

use Erpify\Shared\Images\Domain\DerivativeOrigin;
use Erpify\Shared\Images\Domain\Entity\Image;
use Erpify\Shared\Images\Domain\ImageId;

/**
 * Aggregate-lifecycle port backed by the system of record. There is no search port beside it: this
 * module answers by identity only, and nothing here lists or filters images.
 *
 * The whole surface speaks {@see ImageId}. No method accepts or returns a path, a URL or a storage
 * key — where the bytes live is the storage port's business and is never part of this contract.
 */
interface ImageRepository
{
    /**
     * Writes the aggregate. It synchronises the unit of work so a refused write surfaces here, where it
     * can be translated, rather than as a raw driver exception at commit time; it does not COMMIT, and
     * it does not decide the transaction boundary, which belongs to the surrounding
     * `TransactionManager::transactional()`.
     *
     * @throws \Erpify\Shared\Persistence\Domain\Exception\ConcurrentUniqueWrite when the identity is taken
     */
    public function save(Image $image): void;

    /**
     * The organization's image. One of another organization, and one of nobody, are absent like one that never existed.
     *
     * `null` means the row is CONFIRMED ABSENT, never that the lookup failed: a database failure raises. Where a caller
     * goes on to delete, reading "I could not look" as "it is not there" destroys something that is.
     */
    public function find(string $organizationId, ImageId $id): ?Image;

    /**
     * The image of nobody that has this id: a person's, who may work in several organizations. An organization's is
     * absent here. `null` as for {@see find()}.
     *
     * The id comes from the row of whoever holds the image, never from a request: this read asks nobody's leave, and
     * the caller has already decided who may see that person.
     */
    public function findOfNobody(ImageId $id): ?Image;

    /**
     * The organization's derivative of `$origin` that renders its part `$part`, or null when none exists; at most one
     * can (a unique constraint). `null` as for {@see find()}.
     */
    public function findByOriginPart(string $organizationId, DerivativeOrigin $origin, int $part): ?Image;

    /**
     * The ids of the organization's images that derive from `$origin`, ascending, after `$after` when given, at most
     * `$limit`. Read fresh on every call: the release re-derives what to delete from the rows that exist, never from a
     * list built once.
     *
     * @return list<ImageId>
     */
    public function idsByOrigin(
        string $organizationId,
        DerivativeOrigin $origin,
        int $limit,
        ?ImageId $after = null,
    ): array;
}

<?php

declare(strict_types=1);

namespace Erpify\Shared\Images\Domain\Repository;

use Erpify\Shared\Images\Domain\ImageId;
use Erpify\Shared\Images\Domain\OwnedOrigin;

/**
 * What the workers of this module do whoever an image belongs to, nobody included: end one a request names, and walk
 * the origins images derive from. A request made by a person reaches images through {@see ImageRepository}, which names
 * whose they are.
 */
interface ImagesOfEveryOrganization
{
    /**
     * Whether the image belongs to an organization other than this one. An image of nobody and an absent one do not.
     * A read that fails raises: "I could not look" is never an answer here.
     */
    public function belongsToAnotherThan(string $organizationId, ImageId $id): bool;

    /**
     * Deletes the row, and is NOT a lifecycle API. Only the physical-deletion handler may call it: what
     * decides that an image is no longer needed is the consuming aggregate, never this module. Exposed
     * as a general primitive, nothing would stop other code from deleting the row outside that protocol
     * and stranding the stored object with no reference to it — the bookkeeping this module refuses to
     * build, and therefore cannot use to find it again. An absent row is a success.
     */
    public function remove(ImageId $id): void;

    /**
     * The distinct origins of type `$type` that images still derive from, ascending by id and then by organization,
     * after `$after` when given, at most `$limit`: what an owner sweeps to find derivatives its own records no longer
     * account for. Two organizations may each hold derivatives of one id, so the id alone does not say where a page
     * ended.
     *
     * @return list<OwnedOrigin>
     */
    public function originsOfType(string $type, int $limit, ?OwnedOrigin $after = null): array;
}

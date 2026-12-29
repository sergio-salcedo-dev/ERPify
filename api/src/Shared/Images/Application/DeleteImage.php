<?php

declare(strict_types=1);

namespace Erpify\Shared\Images\Application;

use Erpify\Shared\Images\Domain\Exception\ImageOfAnotherOrganization;
use Erpify\Shared\Images\Domain\ImageId;
use Erpify\Shared\Images\Domain\Repository\ImagesOfEveryOrganization;
use Erpify\Shared\Images\Domain\Storage\ImageStorage;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Tenancy\Application\TenantNotInContext;

/**
 * Releases an image's bytes and then its row, in that order.
 *
 * **Who decides what.** The consuming aggregate decides an image is no longer needed and publishes the
 * request after its own commit; this module owns the physical removal and nothing else. It never decides an
 * image's lifecycle, and there is no reference counting here to consult — so it cannot, and does not, refuse a
 * request because someone else might still hold the identifier. It refuses one thing: a request made for one
 * organization that names an image of another.
 *
 * **Why bytes first.** The two steps are not atomic and no transaction spans a database and a filesystem,
 * so the only thing available is an order whose every intermediate state is retryable. Bytes first leaves,
 * on a failure in between, a row with no object — which the next delivery resolves, because deleting an
 * absent object is a success. The reverse order would leave an object with no row referencing it, and this
 * module keeps no record that could ever find it again.
 *
 * **Every state, since delivery is at-least-once and two workers can race:**
 * row present + object present → both removed;
 * row present + object absent → the object's absence is success, so the row is removed and the pair is
 * closed. This is the state the paragraph above says the order deliberately produces: it is what a
 * redelivery meets after a crash between the two steps, and enumerating the other four while leaving this
 * one out described a protocol whose whole justification was the case it omitted;
 * row absent + object present → the object is removed anyway, which is what the accepted orphans of the
 * upload path make inevitable;
 * row absent + object absent → nothing happens, and that is success;
 * a failure while READING the row → raised, never mistaken for the row being absent.
 * A storage failure raises according to its own class. Two consecutive runs leave the same final state and
 * neither resurrects the row.
 */
final readonly class DeleteImage
{
    public function __construct(
        private ImageStorage $imageStorage,
        private ImagesOfEveryOrganization $images,
        private TenantContext $tenant,
    ) {
    }

    /**
     * @throws ImageOfAnotherOrganization when the request came from one organization and the image belongs to another;
     *                                    nothing is deleted
     */
    public function delete(ImageId $id): void
    {
        $this->ensureTheRequestMayEnd($id);
        $this->imageStorage->delete($id);
        $this->images->remove($id);
    }

    /**
     * The id reached the queue from a row the publisher had read, so a mismatch is a defect somewhere else; asking costs
     * one read, and the bytes it would destroy are not kept anywhere. A request that names no organization is the end of
     * an image after a schedule or an operator's command, and has nothing to compare.
     */
    private function ensureTheRequestMayEnd(ImageId $id): void
    {
        try {
            $organizationId = $this->tenant->organizationId();
        } catch (TenantNotInContext) {
            return;
        }

        if ($this->images->belongsToAnotherThan($organizationId, $id)) {
            throw ImageOfAnotherOrganization::create();
        }
    }
}

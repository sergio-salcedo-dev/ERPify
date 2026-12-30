<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Connection;
use Erpify\Documents\Document\Domain\Entity\DocumentCustody;
use Erpify\Documents\Document\Domain\ErasedPersonMarker;
use Erpify\Shared\Persistence\Infrastructure\KeysetDistinctIds;
use Erpify\Shared\Privacy\Application\OrganizationPersonReferenceSource;
use Erpify\Shared\Privacy\Application\PersonReferenceSource;
use Erpify\Shared\Privacy\Domain\PersonReferenceAxis;
use Override;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * {@link PersonReferenceSource} over `document_custody.actor_id`, excluding the marker an erasure writes for
 * the reason {@see DbalDocumentUploaderPersonReferences} gives, and a NULL actor, which names the system (a scan's
 * own facts) and is no person: the keyset reader skips NULL on every page. The actor index is what each page seeks
 * through.
 */
final readonly class DbalDocumentCustodyActorPersonReferences implements OrganizationPersonReferenceSource
{
    private KeysetDistinctIds $ids;

    public function __construct(
        #[Target('sweep')]
        Connection $sweepConnection,
        int $pageSize = KeysetDistinctIds::DEFAULT_PAGE_SIZE,
    ) {
        $this->ids = new KeysetDistinctIds($sweepConnection, $pageSize);
    }

    #[Override]
    public function axis(): PersonReferenceAxis
    {
        return PersonReferenceAxis::of(DocumentCustody::class . '::$actorId');
    }

    #[Override]
    public function retainedPersonIds(): array
    {
        return $this->ids->idsOf(
            'document_custody',
            'actor_id',
            'actor_id <> CAST(:marker AS UUID)',
            ['marker' => ErasedPersonMarker::UUID],
        );
    }

    #[Override]
    public function retainedPersonIdsIn(string $organizationId): array
    {
        return $this->ids->idsOf(
            'document_custody',
            'actor_id',
            'actor_id <> CAST(:marker AS UUID) AND organization_id = CAST(:organization_id AS UUID)',
            ['marker' => ErasedPersonMarker::UUID, 'organization_id' => $organizationId],
        );
    }
}

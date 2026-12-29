<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Domain\Entity\OwedAdministratorAlert;
use Erpify\Shared\Persistence\Infrastructure\KeysetDistinctIds;
use Erpify\Shared\Privacy\Application\OrganizationPersonReferenceSource;
use Erpify\Shared\Privacy\Application\PersonReferenceSource;
use Erpify\Shared\Privacy\Domain\PersonReferenceAxis;
use Override;

/**
 * {@link PersonReferenceSource} over `identity_owed_administrator_alert.user_id` via plain DBAL — a `DISTINCT` read
 * in bounded keyset pages ({@see KeysetDistinctIds}), never a mutation and never a hydration.
 *
 * The preventive half proves the identity erasure DELETES these rows; only this read proves they are GONE. A row
 * whose delivery keeps failing waits up to hours between attempts, so one that survived a partial erasure would
 * hold the id until a delivery found the identity gone, and nothing but this read would say so. The `user_id` index
 * is what each page seeks through. Ids only — never the kind or the attempts beside them.
 */
final readonly class DbalOwedAdministratorAlertPersonReferences implements OrganizationPersonReferenceSource
{
    private KeysetDistinctIds $ids;

    public function __construct(Connection $connection, int $pageSize = KeysetDistinctIds::DEFAULT_PAGE_SIZE)
    {
        $this->ids = new KeysetDistinctIds($connection, $pageSize);
    }

    #[Override]
    public function axis(): PersonReferenceAxis
    {
        return PersonReferenceAxis::of(OwedAdministratorAlert::class . '::$userId');
    }

    #[Override]
    public function retainedPersonIds(): array
    {
        return $this->ids->idsOf('identity_owed_administrator_alert', 'user_id');
    }

    #[Override]
    public function retainedPersonIdsIn(string $organizationId): array
    {
        return $this->ids->idsOf(
            'identity_owed_administrator_alert',
            'user_id',
            'organization_id = CAST(:organization_id AS UUID)',
            ['organization_id' => $organizationId],
        );
    }
}

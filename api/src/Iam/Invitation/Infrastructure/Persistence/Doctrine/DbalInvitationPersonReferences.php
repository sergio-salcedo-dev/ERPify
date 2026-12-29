<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Invitation\Domain\Entity\Invitation;
use Erpify\Shared\Persistence\Infrastructure\KeysetDistinctIds;
use Erpify\Shared\Privacy\Application\OrganizationPersonReferenceSource;
use Erpify\Shared\Privacy\Application\PersonReferenceSource;
use Erpify\Shared\Privacy\Domain\PersonReferenceAxis;
use Override;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * {@link PersonReferenceSource} over `iam_invitation.invited_user_id` via plain DBAL — a `DISTINCT` read in
 * bounded keyset pages ({@see KeysetDistinctIds}), never a mutation and never a hydration.
 *
 * Ids only, and that is a confidentiality constraint rather than a convenience: an invitation row carries
 * the at-rest `token_hash`, a credential digest that must reach neither an operator's console nor whatever
 * a monitoring check does with this output.
 *
 * `DISTINCT` is load-bearing here — a person can be invited more than once, so without it one subject is
 * reported once per invitation addressed to them. `invited_user_id` is indexed, so each page is a range scan
 * over that index however large the table grows; `ORDER BY` keeps the set stable across runs so a diffing
 * alert cannot fire on noise.
 *
 * On the connection no row-level security policy holds, because the question is about the ids every organization's rows
 * still name.
 */
final readonly class DbalInvitationPersonReferences implements OrganizationPersonReferenceSource
{
    private KeysetDistinctIds $ids;

    public function __construct(
        #[Autowire(service: 'doctrine.dbal.sweep_connection')]
        Connection $connection,
        int $pageSize = KeysetDistinctIds::DEFAULT_PAGE_SIZE,
    ) {
        $this->ids = new KeysetDistinctIds($connection, $pageSize);
    }

    #[Override]
    public function axis(): PersonReferenceAxis
    {
        return PersonReferenceAxis::of(Invitation::class . '::$invitedUserId');
    }

    #[Override]
    public function retainedPersonIds(): array
    {
        return $this->ids->idsOf('iam_invitation', 'invited_user_id');
    }

    #[Override]
    public function retainedPersonIdsIn(string $organizationId): array
    {
        return $this->ids->idsOf(
            'iam_invitation',
            'invited_user_id',
            'organization_id = CAST(:organization_id AS UUID)',
            ['organization_id' => $organizationId],
        );
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Audit\Fixtures\ToOne;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The owning side of a one-to-one whose inverse side is {@see ReferringAuditedFixture::$backReference}: the
 * column is on this row, so the audited entity's own state holds nothing of it.
 *
 * @internal
 */
#[ORM\Entity]
#[ORM\Table(name: self::TABLE)]
class BackReferenceFixture
{
    public const string TABLE = 'audit_fixture_back_reference';

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::GUID)]
        public string $id,
        #[ORM\OneToOne(targetEntity: ReferringAuditedFixture::class, inversedBy: 'backReference')]
        #[ORM\JoinColumn(name: 'owner_id', referencedColumnName: 'id', nullable: false)]
        public ReferringAuditedFixture $owner,
    ) {
    }
}

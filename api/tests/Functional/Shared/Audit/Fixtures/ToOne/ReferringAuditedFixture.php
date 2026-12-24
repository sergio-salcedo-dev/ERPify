<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Audit\Fixtures\ToOne;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Erpify\Shared\Audit\Domain\AuditedEntity;
use Erpify\Shared\Audit\Domain\AuditResource;
use Erpify\Shared\Audit\Domain\AuditWriteOperation;
use Override;

/**
 * An audited entity holding to-one associations, the mapping shape no aggregate of the application has: an
 * aggregate here references another by id, never by object. It owns one (`referenced`, a column of its own
 * row) and is the inverse side of another (`backReference`, a column of somebody else's row). Mapped by a
 * driver the test builds over this directory alone, onto a table that lives for one transaction.
 *
 * @internal
 */
#[ORM\Entity]
#[ORM\Table(name: self::TABLE)]
class ReferringAuditedFixture implements AuditedEntity
{
    public const string TABLE = 'audit_fixture_referring';

    public const string RESOURCE_TYPE = 'AuditFixture';

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::GUID)]
        public string $id,
        #[ORM\Column(type: Types::STRING, length: 64)]
        public string $label,
        #[ORM\ManyToOne(targetEntity: ReferencedFixture::class)]
        #[ORM\JoinColumn(name: 'referenced_id', referencedColumnName: 'id', nullable: true)]
        public ?ReferencedFixture $referenced = null,
        #[ORM\OneToOne(targetEntity: BackReferenceFixture::class, mappedBy: 'owner')]
        public ?BackReferenceFixture $backReference = null,
    ) {
    }

    #[Override]
    public function auditResource(): AuditResource
    {
        return AuditResource::of(self::RESOURCE_TYPE, $this->id);
    }

    #[Override]
    public function auditAction(AuditWriteOperation $operation): string
    {
        return 'AUDIT_FIXTURE_' . $operation->name;
    }
}

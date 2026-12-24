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
 * An audited entity whose to-one association points at an entity with a composite identifier.
 *
 * @internal
 */
#[ORM\Entity]
#[ORM\Table(name: self::TABLE)]
class ReferringToCompositeAuditedFixture implements AuditedEntity
{
    public const string TABLE = 'audit_fixture_referring_to_composite';

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::GUID)]
        public string $id,
        #[ORM\ManyToOne(targetEntity: CompositeKeyedFixture::class)]
        #[ORM\JoinColumn(name: 'composite_left_id', referencedColumnName: 'left_id', nullable: false)]
        #[ORM\JoinColumn(name: 'composite_right_id', referencedColumnName: 'right_id', nullable: false)]
        public CompositeKeyedFixture $composite,
    ) {
    }

    #[Override]
    public function auditResource(): AuditResource
    {
        return AuditResource::of(ReferringAuditedFixture::RESOURCE_TYPE, $this->id);
    }

    #[Override]
    public function auditAction(AuditWriteOperation $operation): string
    {
        return 'AUDIT_FIXTURE_' . $operation->name;
    }
}

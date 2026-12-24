<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Audit\Fixtures\ToOne;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The entity {@see ReferringAuditedFixture} points at. Mapped by a driver the test builds over this
 * directory alone, onto a table that lives for one transaction: the application's own mapping never sees it.
 *
 * @internal
 */
#[ORM\Entity]
#[ORM\Table(name: self::TABLE)]
class ReferencedFixture
{
    public const string TABLE = 'audit_fixture_referenced';

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::GUID)]
        public string $id,
    ) {
    }
}

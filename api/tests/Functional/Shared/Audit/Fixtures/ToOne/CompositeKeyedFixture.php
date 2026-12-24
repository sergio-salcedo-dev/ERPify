<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Audit\Fixtures\ToOne;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * An entity identified by two columns, which no single id can stand for.
 *
 * @internal
 */
#[ORM\Entity]
#[ORM\Table(name: self::TABLE)]
class CompositeKeyedFixture
{
    public const string TABLE = 'audit_fixture_composite';

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'left_id', type: Types::GUID)]
        public string $leftId,
        #[ORM\Id]
        #[ORM\Column(name: 'right_id', type: Types::GUID)]
        public string $rightId,
    ) {
    }
}

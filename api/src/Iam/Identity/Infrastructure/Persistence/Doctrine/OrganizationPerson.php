<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Erpify\Iam\Identity\Domain\Enum\PersonStatus;
use LogicException;

/**
 * The columns of the view `organization_people`, so that DQL and the search engine can name them. It is never built and
 * never loaded: every read selects {@see \Erpify\Iam\Identity\Domain\Projection\UserRow} from it.
 *
 * It is a view because the engine pages over one source, and a row of the register is made of the membership (roles,
 * suspension, dates), the identity (address, its own status) and, for a person whose invitation was withdrawn, the
 * invitation. The database computes the status, so filtering and sorting by it are the same reading as showing it.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: self::VIEW)]
final readonly class OrganizationPerson
{
    public const string VIEW = 'organization_people';

    /**
     * @param list<string> $roles
     *
     * @throws LogicException always
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'organization_id', type: Types::GUID)]
        public string $organizationId,
        #[ORM\Id]
        #[ORM\Column(type: Types::GUID)]
        public string $id,
        #[ORM\Column]
        public string $email,
        #[ORM\Column(type: Types::JSON)]
        public array $roles,
        #[ORM\Column(enumType: PersonStatus::class)]
        public PersonStatus $status,
        #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $createdAt,
        #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $updatedAt,
        #[ORM\Column(name: 'has_avatar', type: Types::BOOLEAN)]
        public bool $hasAvatar,
    ) {
        throw new LogicException('A row of a view is read, never built.');
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Domain\Enum\IdentityStatus;
use Erpify\Iam\Identity\Domain\Repository\ActiveAdministratorDirectory;
use Erpify\Organization\Membership\Application\OrganizationAdministrators;
use Erpify\Shared\Persistence\Infrastructure\UuidArray;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * Production adapter for {@see ActiveAdministratorDirectory}. Who holds `ADMIN` is published by the context that owns
 * memberships; this one only narrows it to the accounts that are `ACTIVE`, which is what it owns.
 *
 * The narrowing is a plain read. Under READ COMMITTED it sees what committed before it, and whoever else could take one
 * of those accounts out of the set is waiting for the lock this caller holds.
 */
#[AsAlias(ActiveAdministratorDirectory::class)]
final readonly class DoctrineActiveAdministratorDirectory implements ActiveAdministratorDirectory
{
    public function __construct(private Connection $connection, private OrganizationAdministrators $administrators)
    {
    }

    #[Override]
    public function lockAdministration(): void
    {
        $this->administrators->hold();
    }

    #[Override]
    public function includes(string $userId): bool
    {
        return \in_array(\strtolower($userId), $this->active(), true);
    }

    #[Override]
    public function survivesRemovalOf(string $userId): bool
    {
        $active = $this->active();

        // Only the SOLE member of the set drains it, which is one comparison and not two questions. With anyone else in
        // the set an administrator remains whatever the subject is; and somebody the set never held is removed from
        // nothing, so refusing there would answer them with a conflict about an invariant their change does not touch.
        // The comparison is case-insensitive because `Uuid::ensure()` validates a route id without normalising its
        // casing.
        return 1 !== \count($active) || 0 !== \strcasecmp($active[0], $userId);
    }

    #[Override]
    public function holdsAdministratorRole(string $userId): bool
    {
        return $this->administrators->includeAnywhere($userId);
    }

    #[Override]
    public function holdsAdministratorRoleForUpdate(string $userId): bool
    {
        $this->connection->fetchOne(
            'SELECT 1 FROM identity_user WHERE id = CAST(:userId AS uuid) FOR UPDATE',
            ['userId' => $userId],
        );

        return $this->administrators->includeAnywhere($userId);
    }

    /**
     * @return list<string> in lower case, as the store spells them
     */
    private function active(): array
    {
        $ids = $this->connection->fetchFirstColumn(
            'SELECT id FROM identity_user WHERE status = :active AND id = ANY(CAST(:administrators AS uuid[]))',
            [
                'active' => IdentityStatus::ACTIVE->value,
                'administrators' => UuidArray::literal($this->administrators->ids()),
            ],
        );

        return \array_values(\array_filter($ids, \is_string(...)));
    }
}

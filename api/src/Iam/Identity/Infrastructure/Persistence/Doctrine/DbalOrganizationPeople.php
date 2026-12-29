<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Application\OrganizationPeople;
use Erpify\Iam\Identity\Domain\Exception\UserNotFound;
use Erpify\Organization\Membership\Application\OrganizationMembers;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * {@see OrganizationPeople} from the two places that say it: the memberships, asked of the context that owns them, and
 * the revoked invitations of this organization that created the identity they were for.
 */
#[AsAlias(OrganizationPeople::class)]
final readonly class DbalOrganizationPeople implements OrganizationPeople
{
    /** `provisions_identity` leaves out a person who was already here when they were invited. */
    private const string WITHDRAWN = <<<'SQL'
        SELECT DISTINCT i.invited_user_id
        FROM iam_invitation i
        JOIN identity_user u ON u.id = i.invited_user_id AND u.status = 'REVOKED'
        WHERE i.organization_id = :organizationId AND i.provisions_identity AND i.status = 'REVOKED'
        SQL;

    public function __construct(
        private OrganizationMembers $members,
        private Connection $connection,
        private TenantContext $tenant,
    ) {
    }

    #[Override]
    public function ids(): array
    {
        $withdrawn = $this->connection->fetchFirstColumn(
            self::WITHDRAWN,
            ['organizationId' => $this->tenant->organizationId()],
        );

        return \array_values(\array_unique([
            ...$this->members->ids(),
            ...\array_filter($withdrawn, \is_string(...)),
        ]));
    }

    #[Override]
    public function ensureIncludes(string $userId): void
    {
        Uuid::ensure($userId);

        if ($this->members->include($userId) || $this->withdrew($userId)) {
            return;
        }

        throw UserNotFound::withId($userId);
    }

    private function withdrew(string $userId): bool
    {
        return false !== $this->connection->fetchOne(
            self::WITHDRAWN . ' AND i.invited_user_id = :userId',
            ['organizationId' => $this->tenant->organizationId(), 'userId' => $userId],
        );
    }
}

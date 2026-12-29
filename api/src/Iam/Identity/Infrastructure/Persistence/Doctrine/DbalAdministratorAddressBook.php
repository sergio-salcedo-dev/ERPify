<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Domain\Enum\IdentityStatus;
use Erpify\Iam\Identity\Domain\MailRecipient;
use Erpify\Iam\Identity\Domain\Repository\AdministratorAddressBook;
use Erpify\Organization\Membership\Application\OrganizationMembers;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Persistence\Infrastructure\UuidArray;
use JsonException;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * {@see AdministratorAddressBook} over `identity_user`: one unlocked statement, the active-administrator predicate
 * {@see DoctrineActiveAdministratorDirectory} uses, among the members of the organization
 * in context and minus the subject. `locked_until` is not in it, by design.
 */
#[AsAlias(AdministratorAddressBook::class)]
final readonly class DbalAdministratorAddressBook implements AdministratorAddressBook
{
    public function __construct(private Connection $connection, private OrganizationMembers $members)
    {
    }

    /**
     * @throws JsonException never in practice: the operand is a constant list of one enum value
     *
     * @return list<MailRecipient>
     */
    #[Override]
    public function activeAdministratorsOtherThan(string $userId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT id, email
                FROM identity_user
                WHERE status = :active
                  AND roles::jsonb @> CAST(:adminRole AS jsonb)
                  AND id <> CAST(:userId AS uuid)
                  AND id = ANY(CAST(:members AS uuid[]))
                ORDER BY id
                SQL,
            [
                'active' => IdentityStatus::ACTIVE->value,
                'adminRole' => \json_encode([Role::ADMIN->value], JSON_THROW_ON_ERROR),
                'userId' => $userId,
                'members' => UuidArray::literal($this->members->ids()),
            ],
        );

        $recipients = [];

        foreach ($rows as $row) {
            ['id' => $id, 'email' => $email] = $row + ['id' => null, 'email' => null];

            if (\is_string($id) && \is_string($email)) {
                $recipients[] = new MailRecipient($id, $email);
            }
        }

        return $recipients;
    }
}

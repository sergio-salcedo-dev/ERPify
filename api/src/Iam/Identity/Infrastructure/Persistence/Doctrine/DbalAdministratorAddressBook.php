<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Domain\Enum\IdentityStatus;
use Erpify\Iam\Identity\Domain\MailRecipient;
use Erpify\Iam\Identity\Domain\Repository\AdministratorAddressBook;
use Erpify\Organization\Membership\Application\OrganizationAdministrators;
use Erpify\Shared\Persistence\Infrastructure\UuidArray;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * {@see AdministratorAddressBook} over `identity_user`: one unlocked statement for which of the organization's
 * administrators, published by the context that owns memberships, have an account that is `ACTIVE`, minus the subject.
 * `locked_until` is not in it, by design.
 */
#[AsAlias(AdministratorAddressBook::class)]
final readonly class DbalAdministratorAddressBook implements AdministratorAddressBook
{
    public function __construct(private Connection $connection, private OrganizationAdministrators $administrators)
    {
    }

    /**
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
                  AND id <> CAST(:userId AS uuid)
                  AND id = ANY(CAST(:administrators AS uuid[]))
                ORDER BY id
                SQL,
            [
                'active' => IdentityStatus::ACTIVE->value,
                'userId' => $userId,
                'administrators' => UuidArray::literal($this->administrators->ids()),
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

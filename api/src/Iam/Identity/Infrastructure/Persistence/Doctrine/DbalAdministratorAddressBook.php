<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Domain\Enum\IdentityStatus;
use Erpify\Iam\Identity\Domain\Repository\AdministratorAddressBook;
use Erpify\Shared\Access\Domain\Role;
use JsonException;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * {@see AdministratorAddressBook} over `identity_user`: one unlocked statement, the active-administrator predicate
 * {@see DoctrineActiveAdministratorDirectory} uses, minus the subject. `locked_until` is not in it, by design.
 */
#[AsAlias(AdministratorAddressBook::class)]
final readonly class DbalAdministratorAddressBook implements AdministratorAddressBook
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @throws JsonException never in practice: the operand is a constant list of one enum value
     *
     * @return list<string>
     */
    #[Override]
    public function activeAdministratorsOtherThan(string $userId): array
    {
        $addresses = $this->connection->fetchFirstColumn(
            <<<'SQL'
                SELECT email
                FROM identity_user
                WHERE status = :active
                  AND roles::jsonb @> CAST(:adminRole AS jsonb)
                  AND id <> CAST(:userId AS uuid)
                ORDER BY id
                SQL,
            [
                'active' => IdentityStatus::ACTIVE->value,
                'adminRole' => \json_encode([Role::ADMIN->value], JSON_THROW_ON_ERROR),
                'userId' => $userId,
            ],
        );

        return \array_values(\array_filter($addresses, \is_string(...)));
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Erpify\Organization\Membership\Application\StoredMembershipRoles;
use Erpify\Organization\Membership\Application\StoredMembershipRolesUnreadable;
use Erpify\Shared\Access\Domain\Role;
use Override;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * {@link StoredMembershipRoles} by plain DBAL, never by hydration: the entity drops the values this looks for, and
 * cannot be loaded at all from a malformed row.
 *
 * On the connection no row-level security policy holds: the control is about the rows of every organization, and with
 * nobody in context the policy would show it none, which reads as clean.
 */
final readonly class DbalStoredMembershipRoles implements StoredMembershipRoles
{
    /**
     * What a JSON `null` element is reported as. It reads like the stored text `"null"`, and both are findings with the
     * same repair.
     */
    private const string NULL_ELEMENT = 'null';

    public function __construct(
        #[Autowire(service: 'doctrine.dbal.sweep_connection')]
        private Connection $connection,
    ) {
    }

    #[Override]
    public function valuesOutsideTheEnum(): array
    {
        // The CASE keeps one malformed row from failing the whole read: the expansion runs before any WHERE could leave
        // the row out. And `value IS NULL OR` is needed because a JSON null expands to SQL NULL, for which NOT IN is
        // never true.
        $sql = <<<'SQL'
            SELECT DISTINCT COALESCE(stored.value, :nullElement) AS orphan
            FROM membership
            CROSS JOIN LATERAL json_array_elements_text(
                CASE WHEN json_typeof(membership.roles) = 'array' THEN membership.roles ELSE '[]'::json END
            ) AS stored(value)
            WHERE stored.value IS NULL OR stored.value NOT IN (:known)
            ORDER BY orphan
            SQL;

        try {
            $values = $this->connection->fetchFirstColumn(
                $sql,
                [
                    'nullElement' => self::NULL_ELEMENT,
                    'known' => \array_map(static fn (Role $role): string => $role->value, Role::cases()),
                ],
                ['known' => ArrayParameterType::STRING],
            );
        } catch (Exception $exception) {
            throw StoredMembershipRolesUnreadable::because($exception);
        }

        foreach ($values as $value) {
            if (!\is_string($value)) {
                throw StoredMembershipRolesUnreadable::because();
            }
        }

        return $values;
    }

    #[Override]
    public function malformed(): int
    {
        try {
            $count = $this->connection->fetchOne(
                "SELECT COUNT(*) FROM membership WHERE json_typeof(roles) <> 'array'",
            );
        } catch (Exception $exception) {
            throw StoredMembershipRolesUnreadable::because($exception);
        }

        return \is_numeric($count) ? (int) $count : throw StoredMembershipRolesUnreadable::because();
    }
}

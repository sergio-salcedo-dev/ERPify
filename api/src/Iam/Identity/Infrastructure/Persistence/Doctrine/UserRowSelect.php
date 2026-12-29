<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine;

use Erpify\Iam\Identity\Domain\Projection\UserRow;

/**
 * The one spelling of "a {@see UserRow} out of {@see OrganizationPerson}": the list and the detail select it alike.
 */
final readonly class UserRowSelect
{
    private function __construct()
    {
    }

    public static function from(string $alias): string
    {
        return \sprintf(
            'NEW %1$s(%2$s.id, %2$s.email, %2$s.roles, %2$s.status, %2$s.createdAt, %2$s.updatedAt, %2$s.hasAvatar)',
            UserRow::class,
            $alias,
        );
    }
}

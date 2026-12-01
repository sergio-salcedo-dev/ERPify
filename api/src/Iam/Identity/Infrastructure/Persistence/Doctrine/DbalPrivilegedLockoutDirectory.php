<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Application\CorruptIdentityRow;
use Erpify\Iam\Identity\Domain\Repository\PrivilegedLockoutDirectory;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * {@see PrivilegedLockoutDirectory} over `identity_user`: a privileged lockout later than the one the last alert
 * reported, or never reported. Rare by construction — an administrator's lock — so a scan of the table is the whole
 * plan, as for {@see DoctrineLockedIdentityDirectory}.
 */
#[AsAlias(PrivilegedLockoutDirectory::class)]
final readonly class DbalPrivilegedLockoutDirectory implements PrivilegedLockoutDirectory
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @throws CorruptIdentityRow when a row holds something an identity id cannot be — the sweep's output is an
     *                            absence, so a dropped candidate would be an alert nobody knows was skipped
     *
     * @return list<string>
     */
    #[Override]
    public function owedAlerts(): array
    {
        $ids = $this->connection->fetchFirstColumn(
            <<<'SQL'
                SELECT id
                FROM identity_user
                WHERE privileged_lockout_at IS NOT NULL
                  AND (
                      privileged_lockout_reported_at IS NULL
                      OR privileged_lockout_reported_at < privileged_lockout_at
                  )
                ORDER BY id
                SQL,
        );

        return \array_map($this->asIdentityId(...), $ids);
    }

    private function asIdentityId(mixed $id): string
    {
        if (!\is_string($id)) {
            throw CorruptIdentityRow::idIsNotAString('identity_user.id');
        }

        return $id;
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Application\CorruptIdentityRow;
use Erpify\Iam\Identity\Domain\Repository\UntoldLockoutDirectory;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * {@see UntoldLockoutDirectory} over `identity_user`: a lockout whose ordinal is past the last one its owner was told
 * about. The table is small and the tick runs every five minutes, so a scan is the whole plan and no index is kept for
 * it.
 */
#[AsAlias(UntoldLockoutDirectory::class)]
final readonly class DbalUntoldLockoutDirectory implements UntoldLockoutDirectory
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @throws CorruptIdentityRow when a row holds something an identity id cannot be — the sweep's output is
     *                            an absence, so a dropped candidate would be a notice nobody knows was skipped
     *
     * @return list<string>
     */
    #[Override]
    public function lockouts(): array
    {
        $ids = $this->connection->fetchFirstColumn(
            <<<'SQL'
                SELECT id
                FROM identity_user
                WHERE lockout_seq > lockout_notified_seq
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

<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Application\CorruptIdentityRow;
use Erpify\Iam\Identity\Domain\Repository\UnreportedLockoutDirectory;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * {@see UnreportedLockoutDirectory} over `identity_user`: a lockout whose ordinal is past the last one dealt
 * with. Its rows leave on the tick that finds them, and a scan of the table is the whole plan, as for
 * {@see DoctrineLockedIdentityDirectory}.
 */
#[AsAlias(UnreportedLockoutDirectory::class)]
final readonly class DbalUnreportedLockoutDirectory implements UnreportedLockoutDirectory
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
    public function lockouts(): array
    {
        $ids = $this->connection->fetchFirstColumn(
            <<<'SQL'
                SELECT id
                FROM identity_user
                WHERE lockout_seq > lockout_reported_seq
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

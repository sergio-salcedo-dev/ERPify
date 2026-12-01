<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Application\CorruptIdentityRow;
use Erpify\Iam\Identity\Domain\Repository\SecondStepNoticeDirectory;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * {@see SecondStepNoticeDirectory} over `identity_totp_factor`: a lock with no notice stamp, a lock a recovery code
 * lifted before it was told, or a cleared-refusal count or a recovery-code use count still waiting for its notice.
 * All are rare, so a scan of the table is the whole plan.
 */
#[AsAlias(SecondStepNoticeDirectory::class)]
final readonly class DbalSecondStepNoticeDirectory implements SecondStepNoticeDirectory
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @throws CorruptIdentityRow when a row holds something an identity id cannot be — the sweep's output is an
     *                            absence, so a dropped candidate would be a notice nobody knows was skipped
     *
     * @return list<string>
     */
    #[Override]
    public function owedNotices(): array
    {
        $ids = $this->connection->fetchFirstColumn(
            <<<'SQL'
                SELECT user_id
                FROM identity_totp_factor
                WHERE (second_step_locked_at IS NOT NULL AND second_step_lock_notified_at IS NULL)
                   OR lifted_lock_untold_at IS NOT NULL
                   OR cleared_failures_pending_notice > 0
                   OR recovery_codes_used_pending_notice > 0
                ORDER BY user_id
                SQL,
        );

        return \array_map($this->asIdentityId(...), $ids);
    }

    private function asIdentityId(mixed $id): string
    {
        if (!\is_string($id)) {
            throw CorruptIdentityRow::idIsNotAString('identity_totp_factor.user_id');
        }

        return $id;
    }
}

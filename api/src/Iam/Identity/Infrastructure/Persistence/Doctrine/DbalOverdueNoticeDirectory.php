<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Erpify\Iam\Identity\Domain\OverdueNotice;
use Erpify\Iam\Identity\Domain\OverdueNoticeSource;
use Erpify\Iam\Identity\Domain\Repository\OverdueNoticeDirectory;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * {@see OverdueNoticeDirectory} over the three rows that owe a notice. Plain statements, so an alert of a kind this
 * release does not know, which it cannot deliver, is still reported.
 *
 * @phpstan-type OverdueRow array{source: string, id: string, since: string, attempts: int, reported_at: string|null}
 */
#[AsAlias(OverdueNoticeDirectory::class)]
final readonly class DbalOverdueNoticeDirectory implements OverdueNoticeDirectory
{
    public function __construct(private Connection $connection)
    {
    }

    #[Override]
    public function reachingNobodySince(DateTimeImmutable $instant): array
    {
        /** @phpstan-var list<OverdueRow> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT 'administrator-alert' AS source, id, created_at AS since, attempts,
                       overdue_reported_at AS reported_at
                FROM identity_owed_administrator_alert
                WHERE created_at <= :instant
                UNION ALL
                SELECT 'sign-in-lockout', id, lockout_notice_failing_since, lockout_notice_attempts,
                       lockout_notice_overdue_reported_at
                FROM identity_user
                WHERE lockout_notice_failing_since <= :instant
                UNION ALL
                SELECT 'second-step', id, notice_failing_since, notice_attempts, notice_overdue_reported_at
                FROM identity_totp_factor
                WHERE notice_failing_since <= :instant
                ORDER BY since, id
                SQL,
            ['instant' => $instant],
            ['instant' => Types::DATETIME_IMMUTABLE],
        );

        return \array_map(static fn (array $row): OverdueNotice => new OverdueNotice(
            OverdueNoticeSource::from($row['source']),
            $row['id'],
            new DateTimeImmutable($row['since']),
            $row['attempts'],
            null === $row['reported_at'] ? null : new DateTimeImmutable($row['reported_at']),
        ), $rows);
    }

    /**
     * @param OverdueNotice[] $notices
     */
    #[Override]
    public function markReported(array $notices, DateTimeImmutable $at): void
    {
        foreach (OverdueNoticeSource::cases() as $source) {
            $ids = \array_column(
                \array_filter($notices, static fn (OverdueNotice $notice): bool => $source === $notice->source),
                'id',
            );

            if ([] !== $ids) {
                $this->connection->executeStatement(
                    $this->markOf($source),
                    ['at' => $at, 'ids' => $ids],
                    ['at' => Types::DATETIME_IMMUTABLE, 'ids' => ArrayParameterType::STRING],
                );
            }
        }
    }

    private function markOf(OverdueNoticeSource $source): string
    {
        return match ($source) {
            OverdueNoticeSource::AdministratorAlert => 'UPDATE identity_owed_administrator_alert '
                . 'SET overdue_reported_at = :at WHERE id IN (:ids)',
            OverdueNoticeSource::SignInLockout => 'UPDATE identity_user '
                . 'SET lockout_notice_overdue_reported_at = :at WHERE id IN (:ids)',
            OverdueNoticeSource::SecondStep => 'UPDATE identity_totp_factor '
                . 'SET notice_overdue_reported_at = :at WHERE id IN (:ids)',
        };
    }
}

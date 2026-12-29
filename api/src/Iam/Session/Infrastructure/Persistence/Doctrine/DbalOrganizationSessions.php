<?php

declare(strict_types=1);

namespace Erpify\Iam\Session\Infrastructure\Persistence\Doctrine;

use DateTimeInterface;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Exception\RetryableException;
use Erpify\Iam\Session\Domain\Enum\SessionStatus;
use Erpify\Iam\Session\Domain\Exception\SessionStoreUnavailable;
use Erpify\Iam\Session\Domain\Repository\OrganizationSessions;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Persistence\Infrastructure\AffectedRows;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecurityOrganization;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * {@see OrganizationSessions} by plain DBAL: it hydrates no session. A failure of the store is answered as
 * {@see DoctrineSessionRepository} answers it, a lost lock race inside a transaction included, which is left to whoever
 * opened the transaction.
 */
#[AsAlias(OrganizationSessions::class)]
final readonly class DbalOrganizationSessions implements OrganizationSessions
{
    public function __construct(
        private Connection $connection,
        private Clock $clock,
        private RowSecurityOrganization $rowSecurity,
    ) {
    }

    /**
     * PostgreSQL locks after the sort, and a row a rival revoked while this one waited no longer matches and is left
     * out.
     */
    #[Override]
    public function revokeActiveIn(string $organizationId, string $userId): int
    {
        return AffectedRows::from($this->convertingStoreFailure(fn (): mixed => $this->rowSecurity->actingFor(
            $organizationId,
            fn (): int|string => $this->connection->executeStatement(
                <<<'SQL'
                    WITH held AS MATERIALIZED (
                        SELECT h.id FROM iam_session h
                        WHERE h.user_id = CAST(:userId AS UUID)
                          AND h.organization_id = :organizationId
                          AND h.status = :active
                        ORDER BY h.id
                        FOR UPDATE
                    )
                    UPDATE iam_session s
                    SET status = :revoked, revoked_at = :now, updated_at = :now
                    FROM held
                    WHERE s.id = held.id AND s.organization_id = :organizationId
                    SQL,
                [
                    'userId' => $userId,
                    'organizationId' => $organizationId,
                    'active' => SessionStatus::ACTIVE->value,
                    'revoked' => SessionStatus::REVOKED->value,
                    'now' => $this->clock->now()->format(DateTimeInterface::ATOM),
                ],
            ),
        )));
    }

    #[Override]
    public function lastOpenedBy(string $userId): array
    {
        /** @var list<string> */
        return $this->convertingStoreFailure(fn (): mixed => $this->rowSecurity->provenBy(
            $userId,
            fn (): array => $this->connection->fetchFirstColumn(
                <<<'SQL'
                    SELECT organization_id FROM iam_session
                    WHERE user_id = CAST(:userId AS UUID) AND NOT choice_owed
                    GROUP BY organization_id
                    ORDER BY MAX(created_at) DESC, MAX(id::text) DESC
                    SQL,
                ['userId' => $userId],
            ),
        ));
    }

    /**
     * @param callable(): mixed $statement
     */
    private function convertingStoreFailure(callable $statement): mixed
    {
        try {
            return $statement();
        } catch (DbalException $dbalException) {
            if ($dbalException instanceof RetryableException && $this->connection->isTransactionActive()) {
                throw $dbalException;
            }

            throw SessionStoreUnavailable::storeUnreachable($dbalException);
        }
    }
}

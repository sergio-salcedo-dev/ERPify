<?php

declare(strict_types=1);

namespace Erpify\Iam\Session\Infrastructure\Persistence\Doctrine;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Types\Types;
use Erpify\Iam\Session\Domain\Enum\SessionStatus;
use Erpify\Iam\Session\Domain\Exception\SessionStoreUnavailable;
use Erpify\Iam\Session\Domain\Repository\RetiredSessions;
use Erpify\Shared\Persistence\Infrastructure\AffectedRows;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * One statement over the sessions of every organization, on the connection whose role no row-level security policy
 * holds: a session of an organization nobody signs in to any more has to go like any other, and only a worker or a
 * command has that role's credential.
 */
#[AsAlias(RetiredSessions::class)]
final readonly class DbalRetiredSessions implements RetiredSessions
{
    public function __construct(
        #[Autowire(service: 'doctrine.dbal.sweep_connection')]
        private Connection $connection,
    ) {
    }

    /**
     * One directed DELETE, whichever window elapses first. The branches are parenthesised explicitly: leaving
     * them unbracketed would read correctly only because `AND` binds tighter than `OR`, which makes the rule
     * depend on a precedence the next reader has to recall rather than on what the statement says.
     *
     * **Only the revocation branch names a status, and that asymmetry is the rule rather than an oversight.**
     * Revocation is a decision someone took, so it is meaningful only for a row carrying that state; expiry is
     * a property of the row's own clock and applies whatever its status. Keeping `status = ACTIVE` on the
     * expiry branch would let a revocation *extend* a lapsed row's life — a bulk revocation stamps
     * `revoked_at = now` on rows already long past `expires_at`, moving them onto the later clock — so a row
     * dead for months could earn another 30 days because someone changed their password. It also means a
     * status added later cannot quietly fall through both branches and keep its `ip`/`device` for ever.
     *
     * A `REVOKED` row whose `revoked_at` is NULL is never matched by the first branch, because
     * `NULL < :threshold` is unknown; the expiry branch still reaches it once its own clock runs out, so the
     * NULL is a delay rather than a leak. Neither writer can produce one anyway: both stamp it.
     *
     * It is one unbounded statement with no ordering and no advisory lock, so it and an erasure can reach two shared
     * rows in opposite orders. The loser of that deadlock is a sweep that runs again tomorrow or an erasure answered
     * with a retryable 503, and no data is lost.
     */
    #[Override]
    public function deleteRetired(DateTimeImmutable $revokedBefore, DateTimeImmutable $expiredBefore): int
    {
        try {
            $affected = $this->connection->executeStatement(
                'DELETE FROM iam_session '
                . 'WHERE (status = :revoked AND revoked_at < :revokedBefore) OR (expires_at < :expiredBefore)',
                [
                    'revoked' => SessionStatus::REVOKED->value,
                    'revokedBefore' => $revokedBefore,
                    'expiredBefore' => $expiredBefore,
                ],
                ['revokedBefore' => Types::DATETIME_IMMUTABLE, 'expiredBefore' => Types::DATETIME_IMMUTABLE],
            );
        } catch (DbalException $dbalException) {
            throw SessionStoreUnavailable::storeUnreachable($dbalException);
        }

        return AffectedRows::from($affected);
    }
}

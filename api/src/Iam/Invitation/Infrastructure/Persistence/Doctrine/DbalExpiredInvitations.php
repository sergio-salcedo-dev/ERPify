<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Infrastructure\Persistence\Doctrine;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Erpify\Iam\Invitation\Domain\Enum\InvitationStatus;
use Erpify\Iam\Invitation\Domain\Repository\ExpiredInvitations;
use Erpify\Shared\Persistence\Infrastructure\AffectedRows;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * One statement over the invitations of every organization, on the connection whose role no row-level security policy
 * holds: an address has to go from an organization nobody signs in to any more like from any other.
 *
 * **It waits for nobody.** Whoever holds a row is accepting, resending, withdrawing or erasing that invitation, and an
 * erasure takes them one organization after another, an order a sweep over all of them cannot follow: waiting for each
 * other would be a deadlock. A row somebody holds is left for the next sweep, and the date and the status are asked
 * again on each row locked, so one sent again or accepted meanwhile stays.
 */
#[AsAlias(ExpiredInvitations::class)]
final readonly class DbalExpiredInvitations implements ExpiredInvitations
{
    public function __construct(
        #[Autowire(service: 'doctrine.dbal.sweep_connection')]
        private Connection $connection,
    ) {
    }

    #[Override]
    public function endLapsedBefore(DateTimeImmutable $before): int
    {
        return AffectedRows::from($this->connection->executeStatement(
            <<<'SQL'
                WITH lapsed AS MATERIALIZED (
                    SELECT id FROM iam_invitation
                    WHERE status = :pending AND expires_at < :before
                    ORDER BY id
                    FOR UPDATE SKIP LOCKED
                )
                UPDATE iam_invitation
                SET status = :expired, address = NULL, roles = NULL, updated_at = NOW()
                WHERE id IN (SELECT id FROM lapsed)
                SQL,
            [
                'pending' => InvitationStatus::SENT->value,
                'expired' => InvitationStatus::EXPIRED->value,
                'before' => $before,
            ],
            ['before' => Types::DATETIME_IMMUTABLE],
        ));
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Erpify\Documents\Document\Domain\DocumentState;
use Erpify\Documents\Document\Domain\Scanning\DocumentScanBacklog;
use Erpify\Documents\Document\Domain\Scanning\ScanLease;
use Erpify\Documents\Document\Domain\ScanPolicy;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * The scan's candidate lists, on the sweep connection because each is one queue across every organization. `SELECT`
 * only: the transition of a listed row is {@see DbalDocumentScanLeases}'s, on the application's connection and for the
 * row's organization.
 */
#[AsAlias(DocumentScanBacklog::class)]
final readonly class DbalDocumentScanBacklog implements DocumentScanBacklog
{
    private const array CAPS = [
        'max_attempts' => ScanPolicy::MAX_ATTEMPTS,
        'max_outage' => ScanPolicy::MAX_OUTAGE_RETURNS,
    ];

    private const array TYPES = [
        'limit' => Types::INTEGER,
        'max_attempts' => Types::INTEGER,
        'max_outage' => Types::INTEGER,
    ];

    public function __construct(
        #[Target('sweep')]
        private Connection $sweepConnection,
    ) {
    }

    #[Override]
    public function dueCandidates(int $limit): array
    {
        /** @var list<array{organization_id: string, id: string}> $rows */
        $rows = $this->sweepConnection->fetchAllAssociative(
            'SELECT organization_id, id FROM document '
            . 'WHERE state = :received AND promoted_at IS NOT NULL AND next_scan_at <= NOW() '
            . 'AND scan_attempts < :max_attempts AND scan_outage_returns < :max_outage '
            . 'ORDER BY next_scan_at, id LIMIT :limit',
            ['received' => DocumentState::Received->value, 'limit' => $limit] + self::CAPS,
            self::TYPES,
        );

        return OwnedRows::of($rows);
    }

    #[Override]
    public function expiredLeases(int $limit): array
    {
        /** @var list<array{organization_id: string, id: string, lease_epoch: int|numeric-string}> $rows */
        $rows = $this->sweepConnection->fetchAllAssociative(
            'SELECT organization_id, id, lease_epoch FROM document '
            . 'WHERE state = :scanning AND lease_expires_at < NOW() '
            . 'ORDER BY lease_expires_at, id LIMIT :limit',
            ['scanning' => DocumentState::Scanning->value, 'limit' => $limit],
            ['limit' => Types::INTEGER],
        );

        return \array_map(
            static fn (array $row): ScanLease => new ScanLease(
                $row['organization_id'],
                $row['id'],
                (int) $row['lease_epoch'],
            ),
            $rows,
        );
    }

    #[Override]
    public function cappedCandidates(int $limit): array
    {
        /** @var list<array{organization_id: string, id: string}> $rows */
        $rows = $this->sweepConnection->fetchAllAssociative(
            'SELECT organization_id, id FROM document WHERE state = :received '
            . 'AND (scan_attempts >= :max_attempts OR scan_outage_returns >= :max_outage) ORDER BY id LIMIT :limit',
            ['received' => DocumentState::Received->value, 'limit' => $limit] + self::CAPS,
            self::TYPES,
        );

        return OwnedRows::of($rows);
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\ArrayParameterType;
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
 * The scan's candidate lists, on the sweep connection because each is a list across every organization. `SELECT`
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

    /**
     * One read per organization of its own index range, so the cost follows how many organizations there are and not
     * how long one's backlog is.
     */
    #[Override]
    public function dueCandidates(int $limit, array $exceptOrganizations = [], array $exceptDocuments = []): array
    {
        $organizations = [] === $exceptOrganizations ? '' : ' WHERE o.id NOT IN (:left_out)';
        $documents = [] === $exceptDocuments ? '' : ' AND id NOT IN (:tried)';

        /** @var list<array{organization_id: string, id: string}> $rows */
        $rows = $this->sweepConnection->fetchAllAssociative(
            'SELECT organization_id, id FROM ('
            . 'SELECT oldest.organization_id, oldest.id, oldest.next_scan_at, ROW_NUMBER() OVER ('
            . 'PARTITION BY oldest.organization_id ORDER BY oldest.next_scan_at, oldest.id) AS turn '
            . 'FROM organization o CROSS JOIN LATERAL ('
            . 'SELECT organization_id, id, next_scan_at FROM document '
            . 'WHERE document.organization_id = o.id '
            . 'AND state = :received AND promoted_at IS NOT NULL AND next_scan_at <= NOW() '
            . 'AND scan_attempts < :max_attempts AND scan_outage_returns < :max_outage' . $documents
            . ' ORDER BY next_scan_at, id LIMIT :limit) oldest' . $organizations
            . ') due ORDER BY turn, next_scan_at, id LIMIT :limit',
            ['received' => DocumentState::Received->value, 'limit' => $limit] + self::CAPS
                + ([] === $exceptOrganizations ? [] : ['left_out' => $exceptOrganizations])
                + ([] === $exceptDocuments ? [] : ['tried' => $exceptDocuments]),
            self::TYPES + ['left_out' => ArrayParameterType::STRING, 'tried' => ArrayParameterType::STRING],
        );

        return OwnedRows::of($rows);
    }

    #[Override]
    public function expiredLeases(int $limit, ?string $afterId = null, array $exceptOrganizations = []): array
    {
        $page = new SweepPage($afterId, $exceptOrganizations);

        /** @var list<array{organization_id: string, id: string, lease_epoch: int|numeric-string}> $rows */
        $rows = $this->sweepConnection->fetchAllAssociative(
            'SELECT organization_id, id, lease_epoch FROM document '
            . 'WHERE state = :scanning AND lease_expires_at < NOW()' . $page->clause . ' ORDER BY id LIMIT :limit',
            ['scanning' => DocumentState::Scanning->value, 'limit' => $limit] + $page->parameters,
            ['limit' => Types::INTEGER] + $page->types,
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
    public function cappedCandidates(int $limit, ?string $afterId = null, array $exceptOrganizations = []): array
    {
        $page = new SweepPage($afterId, $exceptOrganizations);

        /** @var list<array{organization_id: string, id: string}> $rows */
        $rows = $this->sweepConnection->fetchAllAssociative(
            'SELECT organization_id, id FROM document WHERE state = :received '
            . 'AND (scan_attempts >= :max_attempts OR scan_outage_returns >= :max_outage)'
            . $page->clause . ' ORDER BY id LIMIT :limit',
            ['received' => DocumentState::Received->value, 'limit' => $limit] + self::CAPS + $page->parameters,
            self::TYPES + $page->types,
        );

        return OwnedRows::of($rows);
    }

    #[Override]
    public function waitingForAScan(): int
    {
        $waiting = $this->sweepConnection->fetchOne(
            'SELECT COUNT(*) FROM document WHERE state = :received AND promoted_at IS NOT NULL',
            ['received' => DocumentState::Received->value],
        );

        return \is_numeric($waiting) ? (int) $waiting : 0;
    }
}

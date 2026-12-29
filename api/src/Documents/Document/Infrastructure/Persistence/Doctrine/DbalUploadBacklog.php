<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Infrastructure\Persistence\Doctrine;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Erpify\Documents\Document\Domain\DocumentState;
use Erpify\Documents\Document\Domain\Upload\UploadBacklog;
use Erpify\Documents\Document\Domain\Upload\UploadIntentState;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * The upload sweeps' reads, on the sweep connection because the staging area is one for every organization: an object
 * whose owner the connection could not see would look like an orphan and be deleted. `SELECT` only: a listed row is
 * written through the repositories, on the application's connection and for the row's organization.
 */
#[AsAlias(UploadBacklog::class)]
final readonly class DbalUploadBacklog implements UploadBacklog
{
    public function __construct(
        #[Target('sweep')]
        private Connection $sweepConnection,
    ) {
    }

    #[Override]
    public function reapCandidates(int $limit, ?string $afterId = null, array $exceptOrganizations = []): array
    {
        $page = new SweepPage($afterId, $exceptOrganizations);

        /** @var list<array{organization_id: string, id: string}> $rows */
        $rows = $this->sweepConnection->fetchAllAssociative(
            'SELECT organization_id, id FROM upload_intent WHERE ('
            . '(state = :declared AND ttl_expires_at <= NOW()) '
            . 'OR (state = :streaming AND (lease_expires_at <= NOW() OR upload_deadline_at <= NOW())) '
            . 'OR state = :expired'
            . ')' . $page->clause . ' ORDER BY id LIMIT :limit',
            [
                'declared' => UploadIntentState::Declared->value,
                'streaming' => UploadIntentState::Streaming->value,
                'expired' => UploadIntentState::Expired->value,
                'limit' => $limit,
            ] + $page->parameters,
            ['limit' => Types::INTEGER] + $page->types,
        );

        return OwnedRows::of($rows);
    }

    #[Override]
    public function awaitingPromotion(
        int $olderThanSeconds,
        int $limit,
        ?string $afterId = null,
        array $exceptOrganizations = [],
    ): array {
        $page = new SweepPage($afterId, $exceptOrganizations);

        /** @var list<array{organization_id: string, id: string}> $rows */
        $rows = $this->sweepConnection->fetchAllAssociative(
            'SELECT organization_id, id FROM document WHERE state = :received AND promoted_at IS NULL '
            // `next_scan_at` is the insert's transaction time on the database clock, and nothing moves it before
            // promotion.
            . 'AND next_scan_at <= NOW() - make_interval(secs => :age)' . $page->clause . ' ORDER BY id LIMIT :limit',
            ['received' => DocumentState::Received->value, 'age' => $olderThanSeconds, 'limit' => $limit]
                + $page->parameters,
            ['age' => Types::INTEGER, 'limit' => Types::INTEGER] + $page->types,
        );

        return OwnedRows::of($rows);
    }

    #[Override]
    public function committedBefore(DateTimeImmutable $cutoff, int $limit, array $exceptOrganizations = []): array
    {
        $page = new SweepPage(null, $exceptOrganizations);

        /** @var list<array{organization_id: string, id: string}> $rows */
        $rows = $this->sweepConnection->fetchAllAssociative(
            'SELECT organization_id, id FROM upload_intent WHERE state = :committed AND committed_at < :cutoff'
            . $page->clause . ' ORDER BY committed_at, id LIMIT :limit',
            ['committed' => UploadIntentState::Committed->value, 'cutoff' => $cutoff, 'limit' => $limit]
                + $page->parameters,
            ['cutoff' => Types::DATETIMETZ_IMMUTABLE, 'limit' => Types::INTEGER] + $page->types,
        );

        return OwnedRows::of($rows);
    }

    #[Override]
    public function accountsForScope(string $scopeId): bool
    {
        return true === $this->sweepConnection->fetchOne(
            'SELECT EXISTS (SELECT 1 FROM document WHERE scope_id = CAST(:scope_id AS UUID)) '
            . 'OR EXISTS (SELECT 1 FROM upload_intent WHERE scope_id = CAST(:scope_id AS UUID) '
            . 'AND state IN (:declared, :streaming))',
            [
                'scope_id' => \strtolower($scopeId),
                'declared' => UploadIntentState::Declared->value,
                'streaming' => UploadIntentState::Streaming->value,
            ],
        );
    }
}

<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Erpify\Documents\Document\Domain\CustodyEvent;
use Erpify\Documents\Document\Domain\DocumentState;
use Erpify\Documents\Document\Domain\Erasure\DerivativeReleaseBacklog;
use Erpify\Shared\Uuid\Domain\Uuid;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * The derivative sweeps' reads, on the sweep connection because an image store shared by every organization is compared
 * with every organization's documents. `SELECT` only: a listed row is written by {@see DbalDocumentDerivativeReleases},
 * on the application's connection and for the row's organization.
 */
#[AsAlias(DerivativeReleaseBacklog::class)]
final readonly class DbalDerivativeReleaseBacklog implements DerivativeReleaseBacklog
{
    public function __construct(
        #[Target('sweep')]
        private Connection $sweepConnection,
    ) {
    }

    #[Override]
    public function awaitingDerivativeRelease(
        int $rerequestAfterSeconds,
        int $limit,
        ?string $afterId = null,
        array $exceptOrganizations = [],
    ): array {
        $page = new SweepPage($afterId, $exceptOrganizations);

        /** @var list<array{organization_id: string, id: string}> $rows */
        $rows = $this->sweepConnection->fetchAllAssociative(
            'SELECT organization_id, id FROM document WHERE state = :erased AND derivatives_released_at IS NULL '
            . 'AND (derivatives_requested_at IS NULL '
            . 'OR derivatives_requested_at < NOW() - make_interval(secs => :wait))'
            . $page->clause . ' ORDER BY id LIMIT :limit',
            ['erased' => DocumentState::Erased->value, 'wait' => $rerequestAfterSeconds, 'limit' => $limit]
                + $page->parameters,
            ['wait' => Types::INTEGER, 'limit' => Types::INTEGER] + $page->types,
        );

        return OwnedRows::of($rows);
    }

    #[Override]
    public function awaitingConfirmation(
        int $rerequestAfterSeconds,
        int $limit,
        ?string $afterId = null,
        array $exceptOrganizations = [],
    ): array {
        $page = new SweepPage($afterId, $exceptOrganizations);

        /** @var list<array{organization_id: string, id: string}> $rows */
        $rows = $this->sweepConnection->fetchAllAssociative(
            'SELECT organization_id, id FROM document WHERE state = :erased AND derivatives_released_at IS NULL '
            . 'AND derivatives_requested_at >= NOW() - make_interval(secs => :wait)'
            . $page->clause . ' ORDER BY id LIMIT :limit',
            ['erased' => DocumentState::Erased->value, 'wait' => $rerequestAfterSeconds, 'limit' => $limit]
                + $page->parameters,
            ['wait' => Types::INTEGER, 'limit' => Types::INTEGER] + $page->types,
        );

        return OwnedRows::of($rows);
    }

    #[Override]
    public function derivativesOverdue(int $olderThanSeconds, int $limit): array
    {
        /** @phpstan-var list<string> */
        return $this->sweepConnection->fetchFirstColumn(
            'SELECT d.id FROM document d WHERE d.state = :erased AND d.derivatives_released_at IS NULL AND EXISTS ('
            . 'SELECT 1 FROM document_custody c WHERE c.document_id = d.id AND c.event = :event '
            . 'AND GREATEST(c.created_at, d.erasure_reopened_at) < NOW() - make_interval(secs => :age)) '
            . 'ORDER BY d.id LIMIT :limit',
            [
                'erased' => DocumentState::Erased->value,
                'event' => CustodyEvent::Erased->value,
                'age' => $olderThanSeconds,
                'limit' => $limit,
            ],
            ['age' => Types::INTEGER, 'limit' => Types::INTEGER],
        );
    }

    #[Override]
    public function statesOf(array $documentIds): array
    {
        if ([] === $documentIds) {
            return [];
        }

        foreach ($documentIds as $documentId) {
            Uuid::ensure($documentId);
        }

        $states = [];
        $rows = $this->sweepConnection->fetchAllAssociative(
            'SELECT id, state, derivatives_released_at IS NOT NULL AS released FROM document WHERE id IN (:ids)',
            ['ids' => \array_map(strtolower(...), $documentIds)],
            ['ids' => ArrayParameterType::STRING],
        );

        foreach ($rows as $row) {
            $id = $row['id'] ?? null;
            $state = $row['state'] ?? null;

            if (\is_string($id) && \is_string($state)) {
                $states[$id] = ['state' => $state, 'releaseConfirmed' => true === ($row['released'] ?? null)];
            }
        }

        return $states;
    }
}

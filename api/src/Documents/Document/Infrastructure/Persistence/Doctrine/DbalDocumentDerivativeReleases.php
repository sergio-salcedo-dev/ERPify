<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Connection;
use Erpify\Documents\Document\Domain\DocumentState;
use Erpify\Documents\Document\Domain\Erasure\DocumentDerivativeReleases;
use Erpify\Shared\Uuid\Domain\Uuid;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * The derivative release's statements on `document`, every judgement of time the database's. Its two markers are
 * written by plain statements guarded on `Erased`, so they can never move a row's state.
 */
#[AsAlias(DocumentDerivativeReleases::class)]
final readonly class DbalDocumentDerivativeReleases implements DocumentDerivativeReleases
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[Override]
    public function markDerivativesRequested(string $organizationId, string $documentId): bool
    {
        Uuid::ensure($documentId);

        return 1 === $this->connection->executeStatement(
            'UPDATE document SET derivatives_requested_at = NOW() '
            . 'WHERE id = CAST(:id AS UUID) AND organization_id = :organization_id '
            . 'AND state = :erased AND derivatives_released_at IS NULL',
            [
                'id' => \strtolower($documentId),
                'organization_id' => $organizationId,
                'erased' => DocumentState::Erased->value,
            ],
        );
    }

    #[Override]
    public function markDerivativesReleased(string $organizationId, string $documentId): bool
    {
        Uuid::ensure($documentId);

        return 1 === $this->connection->executeStatement(
            'UPDATE document SET derivatives_released_at = NOW() '
            . 'WHERE id = CAST(:id AS UUID) AND organization_id = :organization_id '
            . 'AND state = :erased AND derivatives_released_at IS NULL',
            [
                'id' => \strtolower($documentId),
                'organization_id' => $organizationId,
                'erased' => DocumentState::Erased->value,
            ],
        );
    }
}

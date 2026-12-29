<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Erpify\Documents\Document\Domain\CustodyEvent;
use Erpify\Documents\Document\Domain\DocumentState;
use Erpify\Documents\Document\Domain\Erasure\DocumentErasureBacklog;
use Erpify\Documents\Document\Domain\Erasure\ErasedObject;
use Erpify\Documents\Document\Domain\Erasure\ScopeOwner;
use Erpify\Shared\Uuid\Domain\Uuid;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * The erasure's candidate lists, on the sweep connection because the ledger, the store and the alarms belong to the
 * installation. `SELECT` only: a listed row is written by {@see DbalDocumentErasures}, on the application's connection
 * and for the row's organization.
 */
#[AsAlias(DocumentErasureBacklog::class)]
final readonly class DbalDocumentErasureBacklog implements DocumentErasureBacklog
{
    public function __construct(
        #[Target('sweep')]
        private Connection $sweepConnection,
    ) {
    }

    #[Override]
    public function awaitingObjectDeletion(
        int $limit,
        ?string $afterId = null,
        array $exceptOrganizations = [],
    ): array {
        $page = new SweepPage($afterId, $exceptOrganizations);

        /** @var list<array{organization_id: string, id: string, scope_id: string}> $rows */
        $rows = $this->sweepConnection->fetchAllAssociative(
            'SELECT organization_id, id, scope_id FROM document WHERE state = :erased AND object_deleted_at IS NULL'
            . $page->clause . ' ORDER BY id LIMIT :limit',
            ['erased' => DocumentState::Erased->value, 'limit' => $limit] + $page->parameters,
            ['limit' => Types::INTEGER] + $page->types,
        );

        return \array_map(
            static fn (array $row): ErasedObject => new ErasedObject(
                $row['organization_id'],
                $row['id'],
                $row['scope_id'],
            ),
            $rows,
        );
    }

    #[Override]
    public function objectsOverdue(int $olderThanSeconds, int $limit): array
    {
        /** @phpstan-var list<string> */
        return $this->sweepConnection->fetchFirstColumn(
            'SELECT d.id FROM document d WHERE d.state = :erased AND d.object_deleted_at IS NULL AND EXISTS ('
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
    public function ownerOfScope(string $scopeId): ?ScopeOwner
    {
        Uuid::ensure($scopeId);

        /** @var array{organization_id: string, document_id: string|null}|false $row */
        $row = $this->sweepConnection->fetchAssociative(
            'SELECT organization_id, id AS document_id, 0 AS preference FROM document '
            . 'WHERE scope_id = CAST(:scope_id AS UUID) '
            . 'UNION ALL SELECT organization_id, NULL, 1 FROM upload_intent '
            . 'WHERE scope_id = CAST(:scope_id AS UUID) ORDER BY preference LIMIT 1',
            ['scope_id' => \strtolower($scopeId)],
        );

        return false === $row ? null : new ScopeOwner($row['organization_id'], $row['document_id']);
    }
}

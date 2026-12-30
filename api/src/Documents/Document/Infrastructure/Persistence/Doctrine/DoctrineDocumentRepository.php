<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Erpify\Documents\Document\Domain\Entity\Document;
use Erpify\Documents\Document\Domain\Entity\DocumentCustody;
use Erpify\Documents\Document\Domain\ErasedPersonMarker;
use Erpify\Documents\Document\Domain\Exception\DocumentNotFound;
use Erpify\Documents\Document\Domain\Repository\DocumentRepository;
use Erpify\Shared\Persistence\Domain\Exception\ConcurrentUniqueWrite;
use Erpify\Shared\Persistence\Infrastructure\ViolatedUniqueConstraint;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\EachOrganization;
use Erpify\Shared\Uuid\Domain\Uuid;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Throwable;

/**
 * Document persistence by COMPOSITION: the ORM inserts and locks the aggregate, plain DBAL runs the one bulk
 * statement the erasure needs.
 *
 * The anonymisation is DBAL on purpose and loads nothing: an ORM read of the subject's documents would leave
 * managed instances holding the subject's id in the identity map after the rewrite, and a bulk DQL `UPDATE`
 * does not refresh them. Tests that exercise it read the result through DBAL for the same reason.
 *
 * **The rows are taken in `id` order, and the clause is not decoration.** The subject's documents are locked by
 * the inner `SELECT … ORDER BY id FOR UPDATE` before the outer `UPDATE` rewrites any of them, so two
 * concurrent erasures reaching overlapping rows (a document one of them uploaded and the other is the actor
 * of) acquire them in one sequence and one waits instead of deadlocking. The custody pass runs after this one,
 * in the same transaction: documents, then custody rows, the order the context declares.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the aggregate, its custody row, the manager, the connection, the
 *                                                   query hint and the three errors it translates
 */
#[AsAlias(DocumentRepository::class)]
final readonly class DoctrineDocumentRepository implements DocumentRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private Connection $connection,
        private DbalDocumentPromotions $promotions,
        private DbalDocumentVersionSlots $series,
        private EachOrganization $eachOrganization,
    ) {
    }

    #[Override]
    public function add(Document $document, DocumentCustody $firstCustody): void
    {
        if (null === $document->predecessorId()) {
            $this->series->open($document->organizationId(), $document->seriesId());
        }

        try {
            $this->entityManager->persist($document);
            $this->entityManager->persist($firstCustody);
            $this->entityManager->flush();
        } catch (Throwable $throwable) {
            if (ViolatedUniqueConstraint::is($throwable, Document::IDEMPOTENCY_KEY_CONSTRAINT)) {
                throw ConcurrentUniqueWrite::onWrite('document');
            }

            throw $throwable;
        }
    }

    #[Override]
    public function lockForUpdate(string $organizationId, string $id): Document
    {
        Uuid::ensure($id);

        // A DQL lock query that re-hydrates from the locked row (HINT_REFRESH), as the identity module's lock finders
        // do: the answer is the row as it stands under the lock, never an in-memory snapshot read before it. The
        // functional test files the document through this manager and moves it from a second connection first.
        $document = $this->entityManager->createQueryBuilder()
            ->select('d')
            ->from(Document::class, 'd')
            ->where('d.id = :id')
            ->andWhere('d.organizationId = :organizationId')
            ->setParameter('id', $id)
            ->setParameter('organizationId', $organizationId)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult()
        ;

        if (!$document instanceof Document) {
            throw DocumentNotFound::create();
        }

        return $document;
    }

    #[Override]
    public function anonymiseUploader(string $subjectId, ?string $organizationId = null): int
    {
        Uuid::ensure($subjectId);
        RequiresActiveTransaction::ensure($this->connection, 'Anonymising the uploader of a document');

        return $this->eachOrganization->sum(
            fn (string $each): int => (int) $this->connection->executeStatement(
                'UPDATE document '
                . 'SET uploader_id = CAST(:marker AS UUID), idempotency_key_hash = NULL '
                . 'WHERE id IN ('
                . 'SELECT id FROM document WHERE uploader_id = CAST(:subject_id AS UUID) '
                . 'AND document.organization_id = :organization_id ORDER BY id FOR UPDATE'
                . ') AND document.organization_id = :organization_id',
                [
                    'marker' => ErasedPersonMarker::UUID,
                    'subject_id' => $subjectId,
                    'organization_id' => $each,
                ],
            ),
            $organizationId,
        );
    }

    #[Override]
    public function findById(string $organizationId, string $id): ?Document
    {
        if (!Uuid::isValid($id)) {
            return null;
        }

        return $this->readOne($organizationId, 'd.id = :value', \strtolower($id));
    }

    #[Override]
    public function findByIdempotencyKeyHash(string $organizationId, string $keyHash): ?Document
    {
        return $this->readOne($organizationId, 'd.idempotencyKeyHash = :value', $keyHash);
    }

    #[Override]
    public function existsForScope(string $organizationId, string $scopeId): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT 1 FROM document WHERE scope_id = CAST(:scope_id AS UUID) AND organization_id = :organization_id',
            ['scope_id' => \strtolower($scopeId), 'organization_id' => $organizationId],
        );
    }

    #[Override]
    public function markPromoted(string $organizationId, string $id): bool
    {
        return $this->promotions->markPromoted($organizationId, $id);
    }

    /**
     * A read that re-hydrates from the row (HINT_REFRESH), so a document an earlier statement rewrote in bulk is
     * never answered from a stale instance in the identity map.
     */
    private function readOne(string $organizationId, string $condition, string $value): ?Document
    {
        $document = $this->entityManager->createQueryBuilder()
            ->select('d')
            ->from(Document::class, 'd')
            ->where('d.organizationId = :organizationId')
            ->andWhere($condition)
            ->setParameter('organizationId', $organizationId)
            ->setParameter('value', $value)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult()
        ;

        return $document instanceof Document ? $document : null;
    }
}

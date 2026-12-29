<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Documents\Document;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Documents\Document\Domain\DocumentState;
use Erpify\Documents\Document\Domain\Exception\DocumentNotFound;
use Erpify\Documents\Document\Domain\Upload\UploadIntentState;
use Erpify\Documents\Document\Domain\UploadLimits;
use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\DbalDocumentDerivativeReleases;
use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\DbalDocumentErasures;
use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\DbalDocumentOriginGuard;
use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\DbalDocumentPromotions;
use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\DbalDocumentScanLeases;
use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\DbalDocumentSeriesRepository;
use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\DbalDocumentVersionSlots;
use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\DoctrineDocumentCustodyRepository;
use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\DoctrineDocumentListingRepository;
use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\DoctrineDocumentRepository;
use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\DoctrineUploadIntentRepository;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\DoctrineSearchEngine;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\EachOrganization;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use LogicException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The predicates of the Documents adapters alone, on a connection no policy holds: as the application, a statement
 * that forgot its organization would answer as if it had it. Each row belongs to one organization and is asked for in
 * the name of the other, then of its own, so an answer that is always empty fails too.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") one test over every adapter of the context
 */
#[CoversClass(DbalDocumentDerivativeReleases::class)]
#[CoversClass(DbalDocumentErasures::class)]
#[CoversClass(DbalDocumentOriginGuard::class)]
#[CoversClass(DbalDocumentPromotions::class)]
#[CoversClass(DbalDocumentScanLeases::class)]
#[CoversClass(DbalDocumentSeriesRepository::class)]
#[CoversClass(DbalDocumentVersionSlots::class)]
#[CoversClass(DoctrineDocumentListingRepository::class)]
#[CoversClass(DoctrineDocumentCustodyRepository::class)]
#[CoversClass(DoctrineDocumentRepository::class)]
#[CoversClass(DoctrineUploadIntentRepository::class)]
final class DocumentRepositoriesOwnPredicateFunctionalTest extends KernelTestCase
{
    use PlantsNamedDocuments;
    use PlantsUploadIntents;
    use SeatsAnOrganization;

    private const string MINE = FixedTenantContext::ORGANIZATION_ID;

    private const string THEIRS = FixedTenantContext::OTHER_ORGANIZATION_ID;

    private EntityManagerInterface $entityManager;

    private Connection $unheld;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->emptyDocumentTables();
        $this->seatOrganization(self::MINE);
        $this->seatOrganization(self::THEIRS);
        $this->entityManager = OwnerConnection::entityManagerBeside($this->service(EntityManagerInterface::class));
        $this->unheld = $this->entityManager->getConnection();
        $this->unheld->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->unheld->isTransactionActive()) {
            $this->unheld->rollBack();
        }
        $this->unheld->close();
        parent::tearDown();
    }

    #[Test]
    public function aDocumentIsReadAndPromotedInItsOwnOrganizationAlone(): void
    {
        $hash = \hash('sha256', Uuid::generate());
        $id = $this->plantDocument(Uuid::generate(), DocumentState::Received, $hash, self::THEIRS);
        $scope = $this->unheld->fetchOne('SELECT scope_id FROM document WHERE id = CAST(:id AS UUID)', ['id' => $id]);
        $this->assertIsString($scope);
        $documents = $this->documents();

        $this->assertNull($documents->findById(self::MINE, $id));
        $this->assertNull($documents->findByIdempotencyKeyHash(self::MINE, $hash));
        $this->assertFalse($documents->existsForScope(self::MINE, $scope));
        $this->assertFalse($documents->markPromoted(self::MINE, $id));

        try {
            $documents->lockForUpdate(self::MINE, $id);
            $this->fail("another organization's document is absent");
        } catch (DocumentNotFound) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame($id, $documents->findById(self::THEIRS, $id)?->documentId());
        $this->assertSame($id, $documents->findByIdempotencyKeyHash(self::THEIRS, $hash)?->documentId());
        $this->assertTrue($documents->existsForScope(self::THEIRS, $scope));
        $this->assertTrue($documents->markPromoted(self::THEIRS, $id));
        $this->assertSame($id, $documents->lockForUpdate(self::THEIRS, $id)->documentId());
    }

    #[Test]
    public function aListAndASeriesAreReadInTheirOwnOrganizationAlone(): void
    {
        $id = $this->plantDocument(Uuid::generate(), DocumentState::Ready, organizationId: self::THEIRS);
        $listing = new DoctrineDocumentListingRepository(
            $this->entityManager,
            $this->service(DoctrineSearchEngine::class),
        );
        $series = new DbalDocumentSeriesRepository($this->unheld);

        $this->assertSame([0, 1], $this->bothCounts(
            function (string $organization) use ($listing): int {
                $this->enterOrganization($organization);

                return \count($listing->search($organization, new SearchCriteria())->items);
            },
        ));
        $this->assertSame([0, 1], $this->bothCounts(
            static fn (string $organization): int => \count($listing->findMany($organization, [$id])),
        ));
        $this->assertNull($listing->find(self::MINE, $id));
        $this->assertSame($id, $listing->find(self::THEIRS, $id)?->id);
        $this->assertFalse($series->exists(self::MINE, $id));
        $this->assertTrue($series->exists(self::THEIRS, $id));
        $this->assertSame([], $series->versionsOf(self::MINE, $id, null, 10));
        $this->assertCount(1, $series->versionsOf(self::THEIRS, $id, null, 10));
        $this->assertSame([], $series->unerasedNewestFirst(self::MINE, $id));
        $this->assertSame([$id], $series->unerasedNewestFirst(self::THEIRS, $id));
    }

    #[Test]
    public function aCustodyTrailIsReadInItsOwnOrganizationAlone(): void
    {
        $id = $this->plantDocument(Uuid::generate(), organizationId: self::THEIRS);
        $this->plantCustody($id, 1, Uuid::generate(), self::THEIRS);
        $custody = new DoctrineDocumentCustodyRepository(
            $this->entityManager,
            $this->unheld,
            $this->service(EachOrganization::class),
        );

        $this->assertSame([], $custody->trailAfter(self::MINE, $id, 0, 10));
        $this->assertCount(1, $custody->trailAfter(self::THEIRS, $id, 0, 10));
    }

    #[Test]
    public function aScanIsClaimedSettledAndReopenedInItsOwnOrganizationAlone(): void
    {
        $id = $this->plantDocument(Uuid::generate(), organizationId: self::THEIRS);
        $this->assertTrue($this->documents()->markPromoted(self::THEIRS, $id));
        $this->unheld->executeStatement("UPDATE document SET next_scan_at = NOW() - INTERVAL '1 minute'");
        $leases = new DbalDocumentScanLeases($this->unheld);

        $this->assertNull($leases->claim(self::MINE, $id));
        $epoch = $leases->claim(self::THEIRS, $id)->epoch ?? $this->fail('its own organization claims it');

        $this->assertFalse($leases->markStreaming(self::MINE, $id, $epoch));
        $this->assertTrue($leases->markStreaming(self::THEIRS, $id, $epoch));
        $this->assertFalse($leases->heartbeat(self::MINE, $id, $epoch));
        $this->assertTrue($leases->heartbeat(self::THEIRS, $id, $epoch));
        $this->assertFalse($leases->settle(self::MINE, $id, $epoch, DocumentState::ScanFailed));
        $this->assertTrue($leases->settle(self::THEIRS, $id, $epoch, DocumentState::ScanFailed));
        $this->assertFalse($leases->reopen(self::MINE, $id));
        $this->assertTrue($leases->reopen(self::THEIRS, $id));
    }

    #[Test]
    public function aSeriesIsLockedClosedAndReopenedInItsOwnOrganizationAlone(): void
    {
        $id = $this->plantDocument(Uuid::generate(), DocumentState::Ready, organizationId: self::THEIRS);
        $slots = new DbalDocumentVersionSlots($this->unheld);

        $this->assertTrue($slots->lockSeries(self::THEIRS, $id));

        try {
            $slots->lockSeries(self::MINE, $id);
            $this->fail("another organization's series is absent");
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }

        $this->unheld->executeStatement(
            'UPDATE document_series SET closed_at = NOW() WHERE id = CAST(:id AS UUID)',
            ['id' => $id],
        );
        $this->assertFalse($slots->isSeriesClosed(self::MINE, $id));
        $this->assertTrue($slots->isSeriesClosed(self::THEIRS, $id));
    }

    #[Test]
    public function anErasedDocumentIsMarkedInItsOwnOrganizationAlone(): void
    {
        $id = $this->plantDocument(Uuid::generate(), DocumentState::Ready, organizationId: self::THEIRS);
        $erasures = new DbalDocumentErasures($this->unheld);
        $releases = new DbalDocumentDerivativeReleases($this->unheld);

        $this->assertFalse($erasures->markErased(self::MINE, $id));
        $this->assertTrue($erasures->markErased(self::THEIRS, $id));
        $this->assertFalse($erasures->markObjectDeleted(self::MINE, $id));
        $this->assertTrue($erasures->markObjectDeleted(self::THEIRS, $id));
        $this->assertFalse($releases->markDerivativesRequested(self::MINE, $id));
        $this->assertTrue($releases->markDerivativesRequested(self::THEIRS, $id));
        $this->assertFalse($releases->markDerivativesReleased(self::MINE, $id));
        $this->assertTrue($releases->markDerivativesReleased(self::THEIRS, $id));
        $this->assertFalse($erasures->reopenObjectDeletion(self::MINE, $id));
        $this->assertTrue($erasures->reopenObjectDeletion(self::THEIRS, $id));
    }

    #[Test]
    public function anUploadIsFoundCountedAndPrunedInItsOwnOrganizationAlone(): void
    {
        $actor = Uuid::generate();
        $hash = \hash('sha256', Uuid::generate());
        $declared = $this->plantIntent(
            $actor,
            UploadIntentState::Declared,
            claimed: false,
            keyHash: $hash,
            organizationId: self::THEIRS,
        );
        $this->plantIntent($actor, UploadIntentState::Streaming, organizationId: self::THEIRS);
        $committed = $this->plantIntent(
            $actor,
            UploadIntentState::Committed,
            documentId: Uuid::generate(),
            organizationId: self::THEIRS,
        );
        $intents = new DoctrineUploadIntentRepository(
            $this->entityManager,
            $this->unheld,
            $this->service(EachOrganization::class),
        );
        $now = $intents->now();
        $later = $now->modify('+' . UploadLimits::COMMITTED_RETENTION_SECONDS . ' seconds');

        $this->assertNull($intents->findByKeyHash(self::MINE, $hash));
        $this->assertSame($declared->id, $intents->findByKeyHash(self::THEIRS, $hash)?->id());
        $this->assertNull($intents->lockForUpdate(self::MINE, $declared->id));
        $this->assertSame($declared->id, $intents->lockForUpdate(self::THEIRS, $declared->id)?->id());
        $this->assertSame([0, 1], $this->bothCounts(
            static fn (string $organization): int => $intents->countLiveStreamingFor($organization, $actor, $now),
        ));
        $this->assertSame([0, 1], $this->bothCounts(
            static fn (string $organization): int => $intents->countLiveDeclaredFor($organization, $actor, $now),
        ));
        $this->assertSame([0, 1], $this->bothCounts(
            static fn (string $organization): int => $intents->deleteCommittedAmong(
                $organization,
                [$committed->id],
                new DateTimeImmutable($later->format(DATE_ATOM)),
            ),
        ));
    }

    /**
     * @param callable(string): int $count
     *
     * @return array{int, int} what it counts for the organization that holds nothing, then for the holder
     */
    private function bothCounts(callable $count): array
    {
        return [$count(self::MINE), $count(self::THEIRS)];
    }

    private function documents(): DoctrineDocumentRepository
    {
        return new DoctrineDocumentRepository(
            $this->entityManager,
            $this->unheld,
            new DbalDocumentPromotions($this->unheld),
            new DbalDocumentVersionSlots($this->unheld),
            $this->service(EachOrganization::class),
        );
    }
}

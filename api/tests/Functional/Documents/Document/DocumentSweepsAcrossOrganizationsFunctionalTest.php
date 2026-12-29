<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Documents\Document;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DbalException;
use Erpify\Documents\Document\Application\Erasure\DeleteErasedObjects;
use Erpify\Documents\Document\Application\Erasure\ReleaseErasedDerivatives;
use Erpify\Documents\Document\Application\Erasure\ReplayErasure;
use Erpify\Documents\Document\Application\Scanning\ExpireScanLeases;
use Erpify\Documents\Document\Application\Scanning\ScanDueDocuments;
use Erpify\Documents\Document\Application\Scanning\SweepCappedDocuments;
use Erpify\Documents\Document\Application\Upload\PruneCommittedIntents;
use Erpify\Documents\Document\Application\Upload\ReapUploadIntents;
use Erpify\Documents\Document\Application\Upload\RollForwardPromotions;
use Erpify\Documents\Document\Application\Upload\SweepBudget;
use Erpify\Documents\Document\Application\Upload\SweepStagedOrphans;
use Erpify\Documents\Document\Domain\DocumentState;
use Erpify\Documents\Document\Domain\Erasure\DocumentErasureBacklog;
use Erpify\Documents\Document\Domain\Erasure\DocumentErasures;
use Erpify\Documents\Document\Domain\Erasure\ErasureSystemReason;
use Erpify\Documents\Document\Domain\OwnedRow;
use Erpify\Documents\Document\Domain\ScanPolicy;
use Erpify\Documents\Document\Domain\Storage\DocumentStorage;
use Erpify\Documents\Document\Domain\Storage\StorageArea;
use Erpify\Documents\Document\Domain\Upload\UploadIntentState;
use Erpify\Documents\Document\Domain\UploadLimits;
use Erpify\Documents\Document\Infrastructure\Messenger\Maintenance\CompleteInterruptedErasuresHandler;
use Erpify\Documents\Document\Infrastructure\Messenger\Maintenance\CompleteInterruptedErasuresMessage;
use Erpify\Documents\Document\Infrastructure\Messenger\Maintenance\DeleteErasedObjectsHandler;
use Erpify\Documents\Document\Infrastructure\Messenger\Maintenance\DeleteErasedObjectsMessage;
use Erpify\Documents\Document\Infrastructure\Messenger\Maintenance\ExpireScanLeasesHandler;
use Erpify\Documents\Document\Infrastructure\Messenger\Maintenance\ExpireScanLeasesMessage;
use Erpify\Documents\Document\Infrastructure\Messenger\Maintenance\PruneCommittedIntentsHandler;
use Erpify\Documents\Document\Infrastructure\Messenger\Maintenance\PruneCommittedIntentsMessage;
use Erpify\Documents\Document\Infrastructure\Messenger\Maintenance\ReapUploadIntentsHandler;
use Erpify\Documents\Document\Infrastructure\Messenger\Maintenance\ReapUploadIntentsMessage;
use Erpify\Documents\Document\Infrastructure\Messenger\Maintenance\ReleaseErasedDerivativesHandler;
use Erpify\Documents\Document\Infrastructure\Messenger\Maintenance\ReleaseErasedDerivativesMessage;
use Erpify\Documents\Document\Infrastructure\Messenger\Maintenance\RollForwardPromotionsHandler;
use Erpify\Documents\Document\Infrastructure\Messenger\Maintenance\RollForwardPromotionsMessage;
use Erpify\Documents\Document\Infrastructure\Messenger\Maintenance\ScanDueDocumentsHandler;
use Erpify\Documents\Document\Infrastructure\Messenger\Maintenance\ScanDueDocumentsMessage;
use Erpify\Documents\Document\Infrastructure\Messenger\Maintenance\SweepCappedDocumentsHandler;
use Erpify\Documents\Document\Infrastructure\Messenger\Maintenance\SweepCappedDocumentsMessage;
use Erpify\Documents\Document\Infrastructure\Messenger\Maintenance\SweepStagedOrphansHandler;
use Erpify\Documents\Document\Infrastructure\Messenger\Maintenance\SweepStagedOrphansMessage;
use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\DbalDerivativeReleaseBacklog;
use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\DbalDocumentErasureBacklog;
use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\DbalDocumentScanBacklog;
use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\DbalUploadBacklog;
use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\OwnedRows;
use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\SweepPage;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Tenancy\Application\OrganizationScope;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RefuseFilteredReadsMiddleware;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Erasure\FakeErasureLedger;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The scheduled sweeps of Documents as the scheduler runs them: with no organization in context, under the roles
 * production gives them, over the rows of two organizations. A sweep that could see neither organization would report
 * the same zero as one with nothing to do, so each is asked for the row it changed in both.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") one test over every sweep
 */
#[CoversClass(CompleteInterruptedErasuresHandler::class)]
#[CoversClass(DbalDerivativeReleaseBacklog::class)]
#[CoversClass(DbalDocumentErasureBacklog::class)]
#[CoversClass(DbalDocumentScanBacklog::class)]
#[CoversClass(DbalUploadBacklog::class)]
#[CoversClass(DeleteErasedObjects::class)]
#[CoversClass(ExpireScanLeases::class)]
#[CoversClass(OwnedRow::class)]
#[CoversClass(OwnedRows::class)]
#[CoversClass(PruneCommittedIntents::class)]
#[CoversClass(ReapUploadIntents::class)]
#[CoversClass(RefuseFilteredReadsMiddleware::class)]
#[CoversClass(ReleaseErasedDerivatives::class)]
#[CoversClass(ReplayErasure::class)]
#[CoversClass(RollForwardPromotions::class)]
#[CoversClass(ScanDueDocuments::class)]
#[CoversClass(SweepBudget::class)]
#[CoversClass(SweepCappedDocuments::class)]
#[CoversClass(SweepPage::class)]
#[CoversClass(SweepStagedOrphans::class)]
final class DocumentSweepsAcrossOrganizationsFunctionalTest extends KernelTestCase
{
    use PlantsScannableDocuments;
    use PlantsUploadIntents;
    use SeatsAnOrganization;

    private const string MINE = FixedTenantContext::ORGANIZATION_ID;

    private const string THEIRS = FixedTenantContext::OTHER_ORGANIZATION_ID;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        FakeErasureLedger::reset();
        $this->emptyDocumentTables();
        $this->connection()->executeStatement('DELETE FROM upload_intent');
        $this->seatOrganization(self::MINE);
        $this->seatOrganization(self::THEIRS);
    }

    protected function tearDown(): void
    {
        $this->discardScannableObjects();
        FakeErasureLedger::reset();
        parent::tearDown();
    }

    #[Test]
    public function theScanItsLapsedLeasesAndItsCapServeBothOrganizationsAndOnlyReadOnTheSweepConnection(): void
    {
        $due = $this->forEachOrganization(fn (): string => $this->fileScannableDocument('due'));
        $lapsed = $this->forEachOrganization(fn (): string => $this->fileScannableDocument('lapsed'));
        $capped = $this->forEachOrganization(fn (): string => $this->fileScannableDocument('capped'));
        $this->change($lapsed, "state = 'scanning', lease_epoch = 1, scan_attempts = 1, claimed_at = NOW(), "
            . "lease_expires_at = NOW() - INTERVAL '1 second'");
        $this->change($capped, 'scan_attempts = ' . ScanPolicy::MAX_ATTEMPTS);

        $this->tick(
            static fn (self $test) => $test->service(ScanDueDocumentsHandler::class)(new ScanDueDocumentsMessage()),
        );
        $this->tick(
            static fn (self $test) => $test->service(ExpireScanLeasesHandler::class)(new ExpireScanLeasesMessage()),
        );
        $this->tick(
            static fn (self $test) => $test->service(
                SweepCappedDocumentsHandler::class,
            )(new SweepCappedDocumentsMessage()),
        );

        $this->assertSame(['ready', 'ready'], $this->statesOf($due));
        $this->assertSame(['received', 'received'], $this->statesOf($lapsed), 'the lapsed lease is given back');
        $this->assertSame(['scan_failed', 'scan_failed'], $this->statesOf($capped));
        $this->assertEveryCustodyRowHasTheOrganizationOfItsDocument();
        $this->assertContains('scan_ready', $this->custodyEvents($due[self::THEIRS]));
        $this->assertContains('scan_failed', $this->custodyEvents($capped[self::THEIRS]));
    }

    #[Test]
    public function theUploadSweepsServeBothOrganizationsAndOnlyReadOnTheSweepConnection(): void
    {
        $this->forEachOrganization(
            fn (string $organizationId): string => $this->plantIntent(
                Uuid::generate(),
                UploadIntentState::Expired,
                organizationId: $organizationId,
            )->id,
        );
        $staged = $this->forEachOrganization(fn (): string => $this->fileUnpromotedDocument('staged'));
        $this->change($staged, "next_scan_at = NOW() - INTERVAL '1 hour'");
        $this->forEachOrganization(
            fn (string $organizationId): string => $this->plantIntent(
                Uuid::generate(),
                UploadIntentState::Committed,
                documentId: $staged[self::MINE === $organizationId ? self::MINE : self::THEIRS],
                organizationId: $organizationId,
            )->id,
        );
        $this->connection()->executeStatement(
            "UPDATE upload_intent SET committed_at = NOW() - make_interval(secs => :age) WHERE state = 'committed'",
            ['age' => UploadLimits::COMMITTED_RETENTION_SECONDS + 3_600],
        );
        $this->assertSame(4, $this->rowsIn('upload_intent'), 'two of each organization');

        $this->tick(
            static fn (self $test) => $test->service(ReapUploadIntentsHandler::class)(new ReapUploadIntentsMessage()),
        );
        $this->tick(
            static fn (self $test) => $test->service(
                RollForwardPromotionsHandler::class,
            )(new RollForwardPromotionsMessage()),
        );
        $this->tick(
            static fn (self $test) => $test->service(
                PruneCommittedIntentsHandler::class,
            )(new PruneCommittedIntentsMessage()),
        );

        $this->assertSame(0, $this->rowsIn('upload_intent'), 'abandoned and committed intents of both are gone');
        $this->assertSame(
            2,
            $this->intOf($this->connection()->fetchOne('SELECT COUNT(*) FROM document WHERE promoted_at IS NOT NULL')),
        );
    }

    #[Test]
    public function theStagingSweepDeletesTheObjectNoOrganizationAccountsForAndNoOther(): void
    {
        $documents = $this->forEachOrganization(fn (): string => $this->fileUnpromotedDocument('staged'));
        $intents = $this->forEachOrganization(function (string $organizationId): string {
            $scope = $this->plantIntent(
                Uuid::generate(),
                UploadIntentState::Declared,
                claimed: false,
                organizationId: $organizationId,
            )->scopeId;
            $this->stageBytesOf($scope);

            return $scope;
        });
        $orphan = Uuid::generate();
        $this->stageBytesOf($orphan);
        $accountedFor = [...\array_map($this->scopeOf(...), \array_values($documents)), ...\array_values($intents)];

        foreach ([$orphan, ...$accountedFor] as $scope) {
            $this->ageTheStagedObjectOf($scope);
        }

        $this->tick(
            static fn (self $test) => $test->service(SweepStagedOrphansHandler::class)(new SweepStagedOrphansMessage()),
        );

        $storage = $this->service(DocumentStorage::class);
        $this->assertFalse($storage->has(StorageArea::Staging, $orphan), 'nobody accounts for it');

        foreach ($accountedFor as $scope) {
            $this->assertTrue($storage->has(StorageArea::Staging, $scope), 'a row of one of the two does');
        }
    }

    #[Test]
    public function theErasureSweepsAndTheLedgerServeBothOrganizationsAndOnlyReadOnTheSweepConnection(): void
    {
        $interrupted = $this->forEachOrganization(function (string $organizationId): string {
            $id = $this->plantDocument(Uuid::generate(), DocumentState::Ready, organizationId: $organizationId);
            FakeErasureLedger::plant($this->scopeOf($id), SystemClock::now()->modify('-1 hour'));

            return $id;
        });

        $this->tick(
            static fn (self $test) => $test->service(
                CompleteInterruptedErasuresHandler::class,
            )(new CompleteInterruptedErasuresMessage()),
        );
        $this->tick(
            static fn (self $test) => $test->service(
                DeleteErasedObjectsHandler::class,
            )(new DeleteErasedObjectsMessage()),
        );
        $this->tick(
            static fn (self $test) => $test->service(
                ReleaseErasedDerivativesHandler::class,
            )(new ReleaseErasedDerivativesMessage()),
        );

        $this->assertSame(['erased', 'erased'], $this->statesOf($interrupted));
        $this->assertSame(['erased'], $this->custodyEvents($interrupted[self::MINE]));
        $this->assertSame(['erased'], $this->custodyEvents($interrupted[self::THEIRS]));
        $this->assertEveryCustodyRowHasTheOrganizationOfItsDocument();
        $this->assertSame(2, $this->intOf($this->connection()->fetchOne(
            'SELECT COUNT(*) FROM document WHERE object_deleted_at IS NOT NULL AND derivatives_released_at IS NOT NULL',
        )));
    }

    #[Test]
    public function anErasureTheSystemCompletesIsRecordedInTheCustodyOfItsOrganizationAndNotInTheAuditTrail(): void
    {
        $audited = $this->rowsIn('audit_log');
        $planted = $this->forEachOrganization(
            fn (string $organizationId): string => $this->plantDocument(
                Uuid::generate(),
                DocumentState::Ready,
                organizationId: $organizationId,
            ),
        );
        $replay = $this->service(ReplayErasure::class);

        $replay->replay($this->scopeOf($planted[self::MINE]), ErasureSystemReason::LedgerCompletion);
        $replay->replay($this->scopeOf($planted[self::THEIRS]), ErasureSystemReason::LedgerReplay);

        $this->assertSame(['erased'], $this->custodyEvents($planted[self::MINE]));
        $this->assertSame(['erased'], $this->custodyEvents($planted[self::THEIRS]));
        $this->assertEveryCustodyRowHasTheOrganizationOfItsDocument();
        $this->assertSame($audited, $this->rowsIn('audit_log'));
    }

    #[Test]
    public function anOrganizationWhoseItemsKeepFailingDoesNotHoldBackTheNext(): void
    {
        $failing = [];

        // Older ids first: the queue is in id order, so every one of these is ahead of the other organization's.
        for ($row = 0; $row < SweepBudget::MAX_CONSECUTIVE_FAILURES + 3; ++$row) {
            $failing[] = $this->scopeOf($this->plantErased(self::MINE));
        }

        $served = $this->plantErased(self::THEIRS);
        $storage = new ScriptedDocumentStorage($this->service(DocumentStorage::class));

        foreach ($failing as $scope) {
            $storage->failDeleteFor($scope);
        }

        $log = new TestHandler();
        $limit = SweepBudget::MAX_CONSECUTIVE_FAILURES + 1;

        $done = (new DeleteErasedObjects(
            $this->service(DocumentErasures::class),
            $this->service(DocumentErasureBacklog::class),
            $storage,
            $this->service(OrganizationScope::class),
            new Logger('test', [$log]),
        ))->run($limit);

        $this->assertSame(1, $done, 'the other organization is served in the same tick');
        $this->assertContains(StorageArea::Final->value . ':' . $this->scopeOf($served), $storage->deletes);
        $this->assertSame(
            [self::MINE],
            $log->getRecords()[SweepBudget::MAX_CONSECUTIVE_FAILURES]->context['organizationIds'] ?? null,
        );
    }

    /**
     * The same lists, asked by the role the policies hold: an error and never an empty list.
     *
     * @param callable(Connection): mixed $list
     */
    #[Test]
    #[DataProvider('provideAListReadByARoleThePoliciesHoldIsAnErrorAndNotAnEmptyQueueCases')]
    public function aListReadByARoleThePoliciesHoldIsAnErrorAndNotAnEmptyQueue(callable $list): void
    {
        $application = $this->application();
        $configuration = clone $application->getConfiguration();
        $configuration->setMiddlewares([new RefuseFilteredReadsMiddleware()]);
        $refusing = DriverManager::getConnection($application->getParams(), $configuration);

        try {
            $list($refusing);
            $this->fail('a filtered list must not answer');
        } catch (DbalException $dbalException) {
            $previous = $dbalException->getPrevious();
            $this->assertInstanceOf(DriverException::class, $previous);
            $this->assertSame('42501', $previous->getSQLState());
            $this->assertStringContainsString(
                'query would be affected by row-level security policy',
                $previous->getMessage(),
                'the setting of the connection refuses it before any policy is asked',
            );
        } finally {
            $refusing->close();
        }
    }

    /**
     * @return iterable<string, array{callable(Connection): mixed}>
     */
    public static function provideAListReadByARoleThePoliciesHoldIsAnErrorAndNotAnEmptyQueueCases(): iterable
    {
        yield 'due scans' => [
            static fn (Connection $sweep): array => (new DbalDocumentScanBacklog($sweep))->dueCandidates(5),
        ];
        yield 'uploads to reap' => [
            static fn (Connection $sweep): array => (new DbalUploadBacklog($sweep))->reapCandidates(5),
        ];
        yield 'objects to delete' => [
            static fn (Connection $sweep): array => (new DbalDocumentErasureBacklog($sweep))->awaitingObjectDeletion(5),
        ];
        yield 'derivatives to release' => [
            static fn (Connection $sweep): array => (new DbalDerivativeReleaseBacklog($sweep))
                ->awaitingDerivativeRelease(60, 5),
        ];
    }

    #[Test]
    public function aPageLeavesOutWhatItsRunAlreadyReadAndTheOrganizationsItSetAside(): void
    {
        $first = $this->plantErased(self::MINE);
        $second = $this->plantErased(self::THEIRS);
        $third = $this->plantErased(self::MINE);
        $backlog = $this->service(DocumentErasureBacklog::class);
        $ids = static fn (array $page): array => \array_column($page, 'documentId');

        $this->assertSame([$first, $second, $third], $ids($backlog->awaitingObjectDeletion(10)));
        $this->assertSame([$second, $third], $ids($backlog->awaitingObjectDeletion(10, $first)));
        $this->assertSame([$first, $third], $ids($backlog->awaitingObjectDeletion(10, null, [self::THEIRS])));
    }

    private function stageBytesOf(string $scope): void
    {
        $this->scannableScopes[] = $scope;
        $this->service(DocumentStorage::class)->stageWith($scope, static function ($sink): void {
            \fwrite($sink, 'sealed');
        });
    }

    private function ageTheStagedObjectOf(string $scope): void
    {
        $root = $this->stringOf(self::getContainer()->getParameter('erpify.documents.storage_root'));
        $path = \sprintf(
            '%s/%s/%s/%s/%s',
            $root,
            StorageArea::Staging->value,
            \substr($scope, -4, 2),
            \substr($scope, -2),
            $scope,
        );
        $this->assertTrue(\touch($path, \time() - UploadLimits::STAGING_ORPHAN_AGE_SECONDS - 60));
        \clearstatcache();
    }

    private function plantErased(string $organizationId): string
    {
        return $this->plantDocument(Uuid::generate(), DocumentState::Erased, organizationId: $organizationId);
    }

    private function scopeOf(string $documentId): string
    {
        return $this->stringOf($this->connection()->fetchOne(
            'SELECT scope_id FROM document WHERE id = CAST(:id AS UUID)',
            ['id' => $documentId],
        ));
    }

    /**
     * Runs a tick as the scheduler does: nobody in context before it nor after it, and a sweep connection on which any
     * write is refused by the server.
     *
     * @param callable(self): void $tick
     */
    private function tick(callable $tick): void
    {
        $context = $this->service(ScopedTenantContext::class);
        $context->enter(null);
        $sweep = self::getContainer()->get('doctrine.dbal.sweep_connection');
        $this->assertInstanceOf(Connection::class, $sweep);
        $sweep->executeStatement('SET default_transaction_read_only = on');

        $tick($this);

        $this->assertNull($context->organizationIdIfAny());
    }

    /**
     * @param callable(string): string $plant answers the id of the row it planted
     *
     * @return array{'0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50': string, '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4aff': string}
     */
    private function forEachOrganization(callable $plant): array
    {
        $this->enterOrganization(self::MINE);
        $mine = $plant(self::MINE);
        $this->enterOrganization(self::THEIRS);

        return [self::MINE => $mine, self::THEIRS => $plant(self::THEIRS)];
    }

    /**
     * @param array<string, string> $documentIds
     */
    private function change(array $documentIds, string $assignment): void
    {
        foreach ($documentIds as $documentId) {
            $this->connection()->executeStatement(
                'UPDATE document SET ' . $assignment . ' WHERE id = CAST(:id AS UUID)',
                ['id' => $documentId],
            );
        }
    }

    /**
     * @param array<string, string> $documentIds
     *
     * @return list<string>
     */
    private function statesOf(array $documentIds): array
    {
        return \array_values(\array_map(fn (string $id): string => $this->scanRow($id)['state'], $documentIds));
    }

    private function assertEveryCustodyRowHasTheOrganizationOfItsDocument(): void
    {
        $this->assertGreaterThan(0, $this->rowsIn('document_custody'));
        $this->assertSame(0, $this->intOf($this->connection()->fetchOne(
            'SELECT COUNT(*) FROM document_custody c JOIN document d ON d.id = c.document_id '
            . 'WHERE c.organization_id <> d.organization_id',
        )));
    }
}

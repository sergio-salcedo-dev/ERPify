<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Documents\Document;

use Erpify\Documents\Document\Application\AppendCustody;
use Erpify\Documents\Document\Application\Erasure\ApplyErasure;
use Erpify\Documents\Document\Application\Erasure\DeleteErasedObjects;
use Erpify\Documents\Document\Application\Erasure\ErasureLedger;
use Erpify\Documents\Document\Application\Erasure\ErasureOverrideSwitch;
use Erpify\Documents\Document\Application\Erasure\ErasureProgress;
use Erpify\Documents\Document\Application\Erasure\ReleaseErasedDerivatives;
use Erpify\Documents\Document\Application\Erasure\ReplayErasure;
use Erpify\Documents\Document\Application\Scanning\ExpireScanLeases;
use Erpify\Documents\Document\Application\Scanning\ScanDueDocuments;
use Erpify\Documents\Document\Application\Scanning\SweepCappedDocuments;
use Erpify\Documents\Document\Application\Scanning\WatchScanner;
use Erpify\Documents\Document\Application\Upload\PromoteDocument;
use Erpify\Documents\Document\Application\Upload\PruneCommittedIntents;
use Erpify\Documents\Document\Application\Upload\ReapUploadIntents;
use Erpify\Documents\Document\Application\Upload\RollForwardPromotions;
use Erpify\Documents\Document\Application\Upload\SweepBudget;
use Erpify\Documents\Document\Domain\DocumentState;
use Erpify\Documents\Document\Domain\Erasure\DerivativeReleaseBacklog;
use Erpify\Documents\Document\Domain\Erasure\DocumentDerivativeReleases;
use Erpify\Documents\Document\Domain\Erasure\DocumentErasureBacklog;
use Erpify\Documents\Document\Domain\Erasure\DocumentErasures;
use Erpify\Documents\Document\Domain\Repository\DocumentRepository;
use Erpify\Documents\Document\Domain\Repository\UploadIntentRepository;
use Erpify\Documents\Document\Domain\Scanning\DocumentScanBacklog;
use Erpify\Documents\Document\Domain\Scanning\DocumentScanLeases;
use Erpify\Documents\Document\Domain\ScanPolicy;
use Erpify\Documents\Document\Domain\Storage\DocumentStorage;
use Erpify\Documents\Document\Domain\Upload\UploadBacklog;
use Erpify\Documents\Document\Domain\Upload\UploadIntentState;
use Erpify\Documents\Document\Domain\UploadLimits;
use Erpify\Documents\Document\Infrastructure\Messenger\Maintenance\CompleteInterruptedErasuresHandler;
use Erpify\Documents\Document\Infrastructure\Messenger\Maintenance\CompleteInterruptedErasuresMessage;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Crypto\Application\Keystore;
use Erpify\Shared\Images\Application\DerivativeOrigins;
use Erpify\Shared\Images\Application\ReleaseDerivatives;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Tenancy\Application\OrganizationScope;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Erasure\FakeErasureLedger;
use Erpify\Tests\Double\Scanner\FakeMalwareScanner;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Double\Tenancy\RefusingOrganizationScope;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * One organization cannot hold back the rest: neither with a queue full of rows that fail, nor, in the scans, with a
 * healthy backlog. Each sweep is given more rows of one organization than its limit, all of them ahead of the only row
 * of another, and is asked for that one in the same run.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") one test over every sweep
 * @SuppressWarnings("PHPMD.UnusedPrivateMethod") the closures of the provider reach them through the test
 */
#[CoversClass(CompleteInterruptedErasuresHandler::class)]
#[CoversClass(DeleteErasedObjects::class)]
#[CoversClass(ExpireScanLeases::class)]
#[CoversClass(PruneCommittedIntents::class)]
#[CoversClass(ReapUploadIntents::class)]
#[CoversClass(ReleaseErasedDerivatives::class)]
#[CoversClass(RollForwardPromotions::class)]
#[CoversClass(ScanDueDocuments::class)]
#[CoversClass(SweepBudget::class)]
#[CoversClass(SweepCappedDocuments::class)]
final class DocumentSweepFairnessFunctionalTest extends KernelTestCase
{
    use BuildsScanServices;
    use PlantsScannableDocuments;
    use PlantsUploadIntents;
    use SeatsAnOrganization;

    private const string BROKEN = FixedTenantContext::ORGANIZATION_ID;

    private const string WAITING = FixedTenantContext::OTHER_ORGANIZATION_ID;

    /** Rows a run may finish: one, so the waiting row is reached only by a run that gets past the broken ones. */
    private const int LIMIT = 1;

    /** More than a run may examine: going through them page by page does not reach the row behind them. */
    private const int BROKEN_ROWS = SweepBudget::EXAMINED_PER_LIMIT * self::LIMIT + 2;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        FakeErasureLedger::reset();
        $this->log = new TestHandler();
        $this->emptyDocumentTables();
        $this->connection()->executeStatement('DELETE FROM upload_intent');
        $this->seatOrganization(self::BROKEN);
        $this->seatOrganization(self::WAITING);
    }

    protected function tearDown(): void
    {
        $this->discardScannableObjects();
        FakeErasureLedger::reset();
        parent::tearDown();
    }

    /**
     * @param callable(self, string): string $plant  one row of the organization, answering its id
     * @param callable(self): mixed          $sweep
     * @param callable(self, string): bool   $served whether the row was dealt with
     */
    #[Test]
    #[DataProvider('provideAnOrganizationWhoseRowsAllFailDoesNotHoldBackTheNextCases')]
    public function anOrganizationWhoseRowsAllFailDoesNotHoldBackTheNext(
        callable $plant,
        callable $sweep,
        callable $served,
    ): void {
        $this->enterOrganization(self::BROKEN);
        $broken = [];

        for ($row = 0; $row < self::BROKEN_ROWS; ++$row) {
            $broken[] = $plant($this, self::BROKEN);
        }

        $this->enterOrganization(self::WAITING);
        $waiting = $plant($this, self::WAITING);
        $this->service(ScopedTenantContext::class)->enter(null);

        $sweep($this);

        $this->assertTrue($served($this, $waiting), 'the other organization is served in the same run');

        foreach ($broken as $id) {
            $this->assertFalse($served($this, $id), 'the broken one is not');
        }

        $reported = \array_filter(
            $this->log->getRecords(),
            static fn (mixed $record): bool => [self::BROKEN] === ($record->context['organizationIds'] ?? null),
        );
        $this->assertCount(1, $reported, 'the organization left aside is named once');
    }

    /**
     * @return iterable<string, array{
     *     callable(self, string): string,
     *     callable(self): mixed,
     *     callable(self, string): bool,
     * }>
     *
     * @SuppressWarnings("PHPMD.ExcessiveMethodLength") one case for each sweep
     */
    public static function provideAnOrganizationWhoseRowsAllFailDoesNotHoldBackTheNextCases(): iterable
    {
        yield 'due scans' => [
            static fn (self $test, string $organization): string => $test->scannable($organization),
            static fn (self $test): int => $test->scans($test->refusing())->run(self::LIMIT),
            static fn (self $test, string $id): bool => 'ready' === $test->scanRow($id)['state'],
        ];
        yield 'lapsed leases' => [
            static fn (self $test, string $organization): string => $test->changed(
                $test->plantDocument(Uuid::generate(), organizationId: $organization),
                "promoted_at = NOW(), state = 'scanning', lease_epoch = 1, scan_attempts = 1, claimed_at = NOW(), "
                . "lease_expires_at = NOW() - INTERVAL '1 second'",
            ),
            static fn (self $test): int => (new ExpireScanLeases(
                $test->service(DocumentScanLeases::class),
                $test->service(DocumentScanBacklog::class),
                new FakeMalwareScanner(),
                $test->service(AppendCustody::class),
                $test->service(TransactionManager::class),
                $test->refusing(),
                $test->logger(),
            ))->run(self::LIMIT),
            static fn (self $test, string $id): bool => 'received' === $test->scanRow($id)['state'],
        ];
        yield 'capped documents' => [
            static fn (self $test, string $organization): string => $test->changed(
                $test->plantDocument(Uuid::generate(), organizationId: $organization),
                'promoted_at = NOW(), scan_attempts = ' . ScanPolicy::MAX_ATTEMPTS,
            ),
            static fn (self $test): int => (new SweepCappedDocuments(
                $test->service(DocumentScanLeases::class),
                $test->service(DocumentScanBacklog::class),
                $test->service(AppendCustody::class),
                $test->service(TransactionManager::class),
                $test->refusing(),
                $test->logger(),
            ))->run(self::LIMIT),
            static fn (self $test, string $id): bool => 'scan_failed' === $test->scanRow($id)['state'],
        ];
        yield 'intents to reap' => [
            static fn (self $test, string $organization): string => $test->plantIntent(
                Uuid::generate(),
                UploadIntentState::Expired,
                organizationId: $organization,
            )->id,
            static fn (self $test): int => (new ReapUploadIntents(
                $test->service(UploadIntentRepository::class),
                $test->service(UploadBacklog::class),
                $test->service(DocumentRepository::class),
                $test->service(Keystore::class),
                $test->service(DocumentStorage::class),
                $test->service(TransactionManager::class),
                $test->service(TenantContext::class),
                $test->refusing(),
                $test->logger(),
            ))->reap(self::LIMIT),
            static fn (self $test, string $id): bool => !$test->intentStands($id),
        ];
        yield 'committed intents' => [
            static function (self $test, string $organization): string {
                $id = $test->plantIntent(
                    Uuid::generate(),
                    UploadIntentState::Committed,
                    documentId: Uuid::generate(),
                    organizationId: $organization,
                )->id;
                $test->connection()->executeStatement(
                    'UPDATE upload_intent SET committed_at = NOW() - make_interval(secs => :age) WHERE id = :id',
                    ['age' => UploadLimits::COMMITTED_RETENTION_SECONDS + 3_600, 'id' => $id],
                );

                return $id;
            },
            static fn (self $test): int => (new PruneCommittedIntents(
                $test->service(UploadIntentRepository::class),
                $test->service(UploadBacklog::class),
                $test->service(TransactionManager::class),
                $test->refusing(),
                $test->logger(),
            ))->prune(self::LIMIT),
            static fn (self $test, string $id): bool => !$test->intentStands($id),
        ];
        yield 'documents to promote' => [
            static fn (self $test, string $organization): string => $test->changed(
                self::WAITING === $organization
                    ? $test->fileUnpromotedDocument('staged')
                    : $test->plantDocument(Uuid::generate(), organizationId: $organization),
                "created_at = NOW() - INTERVAL '1 hour'",
            ),
            static fn (self $test): int => $test->promotions()->run(0, self::LIMIT),
            static fn (self $test, string $id): bool => $test->isSet('promoted_at', $id),
        ];
        yield 'objects to delete' => [
            self::plantErased(...),
            static fn (self $test): int => (new DeleteErasedObjects(
                $test->service(DocumentErasures::class),
                $test->service(DocumentErasureBacklog::class),
                $test->service(DocumentStorage::class),
                $test->refusing(),
                $test->logger(),
            ))->run(self::LIMIT),
            static fn (self $test, string $id): bool => $test->isSet('object_deleted_at', $id),
        ];
        yield 'derivatives to release' => [
            self::plantErased(...),
            static fn (self $test): int => (new ReleaseErasedDerivatives(
                $test->service(DocumentDerivativeReleases::class),
                $test->service(DerivativeReleaseBacklog::class),
                $test->service(ReleaseDerivatives::class),
                $test->service(DerivativeOrigins::class),
                $test->refusing(),
                $test->logger(),
            ))->run(self::LIMIT),
            static fn (self $test, string $id): bool => $test->isSet('derivatives_released_at', $id),
        ];
        yield 'interrupted erasures' => [
            static function (self $test, string $organization): string {
                $id = $test->plantDocument(Uuid::generate(), DocumentState::Ready, organizationId: $organization);
                FakeErasureLedger::plant($test->scopeOf($id), SystemClock::now()->modify('-1 hour'));

                return $id;
            },
            static fn (self $test) => (new CompleteInterruptedErasuresHandler(
                $test->service(ErasureLedger::class),
                $test->service(ErasureProgress::class),
                $test->service(DocumentErasureBacklog::class),
                new ReplayErasure(
                    $test->service(ApplyErasure::class),
                    $test->service(DocumentErasureBacklog::class),
                    $test->service(DocumentStorage::class),
                    $test->refusing(),
                ),
                $test->service(ErasureOverrideSwitch::class),
                $test->logger(),
            ))(new CompleteInterruptedErasuresMessage()),
            static fn (self $test, string $id): bool => 'erased' === $test->scanRow($id)['state'],
        ];
    }

    #[Test]
    public function aLongBacklogThatWorksDelaysTheNextOrganizationByItsTurnAndNotByTheBacklog(): void
    {
        $this->enterOrganization(self::BROKEN);
        $backlogged = fn (int $minute): string => $this->changed(
            $this->fileScannableDocument('backlog'),
            "next_scan_at = NOW() - INTERVAL '1 day' + make_interval(mins => " . $minute . ')',
        );
        $third = $backlogged(3);
        $second = $backlogged(2);
        $oldest = $backlogged(1);

        $this->enterOrganization(self::WAITING);
        $only = $this->fileScannableDocument('the only one');
        $this->service(ScopedTenantContext::class)->enter(null);

        $decided = $this->scans($this->service(OrganizationScope::class))->run(2);

        $this->assertSame(2, $decided);
        $this->assertSame('ready', $this->scanRow($only)['state'], 'a day younger than all three, it goes second');
        $this->assertSame('ready', $this->scanRow($oldest)['state'], 'the oldest of the backlog goes first');
        $this->assertSame('received', $this->scanRow($second)['state']);
        $this->assertSame('received', $this->scanRow($third)['state']);
    }

    /**
     * A row of the owner's own queue that could not be read is not counted against any organization.
     */
    #[Test]
    public function anOwnerThatCannotBeReadIsReportedAndNamesNoOrganization(): void
    {
        for ($row = 0; $row < self::BROKEN_ROWS; ++$row) {
            FakeErasureLedger::plant(Uuid::generate(), SystemClock::now()->modify('-1 hour'));
        }

        $backlog = $this->createStub(DocumentErasureBacklog::class);
        $backlog->method('ownerOfScope')->willThrowException(new RuntimeException('the database is gone'));
        (new CompleteInterruptedErasuresHandler(
            $this->service(ErasureLedger::class),
            $this->service(ErasureProgress::class),
            $backlog,
            $this->service(ReplayErasure::class),
            $this->service(ErasureOverrideSwitch::class),
            $this->logger(),
        ))(new CompleteInterruptedErasuresMessage());

        $records = $this->log->getRecords();
        $this->assertCount(SweepBudget::MAX_CONSECUTIVE_FAILURES + 1, $records, 'the run ends at the last failure');
        $summary = ($records[SweepBudget::MAX_CONSECUTIVE_FAILURES] ?? $this->fail('no summary'))->context;
        $this->assertSame([], $summary['organizationIds'] ?? null);
        $this->assertTrue($summary['ownersUnreadable'] ?? null);
    }

    private static function plantErased(self $test, string $organization): string
    {
        return $test->plantDocument(Uuid::generate(), DocumentState::Erased, organizationId: $organization);
    }

    private function scannable(string $organization): string
    {
        return self::WAITING === $organization
            ? $this->fileScannableDocument('waiting')
            : $this->changed(
                $this->plantDocument(Uuid::generate(), organizationId: $organization),
                "promoted_at = NOW(), next_scan_at = NOW() - INTERVAL '1 day'",
            );
    }

    private function scans(OrganizationScope $organizations): ScanDueDocuments
    {
        $scanner = new FakeMalwareScanner();

        return new ScanDueDocuments(
            $this->service(DocumentScanBacklog::class),
            $scanner,
            $this->scanner($scanner),
            $organizations,
            $this->service(WatchScanner::class),
            $this->logger(),
        );
    }

    private function promotions(): RollForwardPromotions
    {
        $documents = $this->service(DocumentRepository::class);
        $transactions = $this->service(TransactionManager::class);
        $tenant = $this->service(TenantContext::class);
        $wakeUp = new RecordingScanWakeUp();

        return new RollForwardPromotions(
            $documents,
            $this->service(UploadBacklog::class),
            new PromoteDocument($this->service(DocumentStorage::class), $documents, $wakeUp, $transactions, $tenant),
            $wakeUp,
            $transactions,
            $tenant,
            $this->refusing(),
            $this->logger(),
        );
    }

    private function refusing(): OrganizationScope
    {
        return new RefusingOrganizationScope($this->service(OrganizationScope::class), self::BROKEN);
    }

    private function logger(): Logger
    {
        return new Logger('observability', [$this->log]);
    }

    private function changed(string $documentId, string $assignment): string
    {
        $this->connection()->executeStatement(
            'UPDATE document SET ' . $assignment . ' WHERE id = CAST(:id AS UUID)',
            ['id' => $documentId],
        );

        return $documentId;
    }

    private function isSet(string $column, string $documentId): bool
    {
        return true === $this->connection()->fetchOne(
            'SELECT ' . $column . ' IS NOT NULL FROM document WHERE id = CAST(:id AS UUID)',
            ['id' => $documentId],
        );
    }

    private function intentStands(string $id): bool
    {
        return false !== $this->connection()->fetchOne('SELECT 1 FROM upload_intent WHERE id = :id', ['id' => $id]);
    }

    private function scopeOf(string $documentId): string
    {
        return $this->stringOf($this->connection()->fetchOne(
            'SELECT scope_id FROM document WHERE id = CAST(:id AS UUID)',
            ['id' => $documentId],
        ));
    }
}

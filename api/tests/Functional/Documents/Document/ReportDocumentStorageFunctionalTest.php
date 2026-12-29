<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Documents\Document;

use Erpify\Documents\Document\Application\ReceiveDocument;
use Erpify\Documents\Document\Domain\Entity\Document;
use Erpify\Documents\Document\Domain\Storage\DocumentStorage;
use Erpify\Documents\Document\Infrastructure\Messenger\Maintenance\ReportDocumentStorageHandler;
use Erpify\Documents\Document\Infrastructure\Messenger\Maintenance\ReportDocumentStorageMessage;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid as RandomUuid;

/**
 * The daily storage report against real Postgres, with a capturing observability logger and a storage whose walk
 * is scripted. Each test runs in a transaction it rolls back, inside which the document tables and the aborted
 * tombstones are emptied: the suite shares one database, and every other test's documents would otherwise be
 * rows this report rightly alarms on.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the handler's real collaborators and a capturing logger
 */
#[CoversClass(ReportDocumentStorageHandler::class)]
final class ReportDocumentStorageFunctionalTest extends KernelTestCase
{
    use PlantsDocumentRows;
    use ResolvesContainerServices;
    use SeatsAnOrganization;

    private TestHandler $log;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->enterOrganization();
        $this->log = new TestHandler();
        $this->emptyDocumentTables();
        $this->connection()->executeStatement('DELETE FROM upload_intent');
        $this->connection()->executeStatement("DELETE FROM dek_keystore WHERE destroy_reason = 'aborted-upload'");
    }

    protected function tearDown(): void
    {
        $this->emptyDocumentTables();
        $this->connection()->executeStatement("DELETE FROM dek_keystore WHERE destroy_reason = 'aborted-upload'");
        parent::tearDown();
    }

    public function testACleanStoreRaisesNoAlarm(): void
    {
        $this->report([]);

        $this->assertSame([], $this->errors());
        $this->assertTrue($this->log->hasInfoThatContains('Document keystore growth.'));
    }

    public function testAFinalObjectWithNoRowIsAlarmed(): void
    {
        $orphan = RandomUuid::v4()->toRfc4122();

        $this->report([$orphan]);

        $this->assertSame(['Final document objects with no row.'], $this->errors());
        $this->assertSame([$orphan], $this->errorContext('Final document objects with no row.', 'scopeIds'));
    }

    public function testARowWithNoObjectIsAlarmed(): void
    {
        $document = $this->receiveDocument();

        $this->report([]);

        $this->assertSame(['Document rows with no stored object.'], $this->errors());
        $this->assertSame(
            [$document->documentId()],
            $this->errorContext('Document rows with no stored object.', 'documentIds'),
        );
    }

    public function testAbortedTombstonesOverTheDailyThresholdAreAlarmed(): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO dek_keystore (encryption_scope_id, wrapped_dek, kek_version, created_at, destroyed_at, '
            . "destroy_reason) SELECT 'Document:' || gen_random_uuid(), NULL, 1, NOW(), NOW(), 'aborted-upload' "
            . 'FROM generate_series(1, :count)',
            ['count' => ReportDocumentStorageHandler::TOMBSTONE_ALARM_PER_DAY + 1],
        );

        $this->report([]);

        $this->assertSame(['Aborted-upload tombstones over threshold.'], $this->errors());
    }

    public function testAPromotionLandingBetweenTheTwoChecksIsNotReportedMissing(): void
    {
        $this->receiveDocument();

        $this->reportWith((new ScriptedDocumentStorage($this->service(DocumentStorage::class)))
            ->walkYields([])
            ->promotionLandsAfterTheFirstCheck());

        $this->assertSame([], $this->errors(), 'the row is looked for in staging first, then in final');
    }

    public function testADocumentRowScanThatReachesItsLimitSaysSo(): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO document_series (id, organization_id, created_at) '
            . 'SELECT gen_random_uuid(), CAST(:organization AS UUID), NOW() FROM generate_series(1, 10001)',
            ['organization' => FixedTenantContext::ORGANIZATION_ID],
        );
        $this->connection()->executeStatement(
            'INSERT INTO document (id, organization_id, scope_id, series_id, uploader_id, state, digest, '
            . 'size_bytes, created_at, '
            . 'updated_at) SELECT s.id, s.organization_id, gen_random_uuid(), s.id, gen_random_uuid(), '
            . "'received', repeat('a', 64), 1, NOW(), NOW() FROM document_series s "
            . 'WHERE NOT EXISTS (SELECT 1 FROM document d WHERE d.series_id = s.id)',
        );

        $this->report([]);

        $this->assertSame('document rows', $this->errorContext('Document storage scan truncated.', 'scanned'));
    }

    public function testAScanThatReachesItsLimitSaysSo(): void
    {
        $scopes = [];

        for ($i = 0; $i <= 10_000; ++$i) {
            $scopes[] = RandomUuid::v4()->toRfc4122();
        }

        $this->report($scopes);

        $this->assertContains('Document storage scan truncated.', $this->errors());
    }

    private function receiveDocument(): Document
    {
        return $this->service(ReceiveDocument::class)->receive(
            RandomUuid::v4()->toRfc4122(),
            Uuid::generate(),
            \hash('sha256', 'gone'),
            4,
        );
    }

    /**
     * @param list<string> $finalScopes what the storage walk of the final area yields
     */
    private function report(array $finalScopes): void
    {
        $storage = new ScriptedDocumentStorage($this->service(DocumentStorage::class));

        $this->reportWith($storage->walkYields($finalScopes));
    }

    private function reportWith(DocumentStorage $storage): void
    {
        (new ReportDocumentStorageHandler($this->connection(), $storage, new Logger('observability', [$this->log])))(
            new ReportDocumentStorageMessage(),
        );
    }

    /**
     * @return list<string>
     */
    private function errors(): array
    {
        return \array_values(\array_map(
            static fn (LogRecord $record): string => $record->message,
            \array_filter(
                $this->log->getRecords(),
                static fn (LogRecord $record): bool => Level::Error === $record->level,
            ),
        ));
    }

    private function errorContext(string $message, string $key): mixed
    {
        foreach ($this->log->getRecords() as $record) {
            if ($message === $record->message) {
                return $record->context[$key] ?? null;
            }
        }

        return null;
    }
}
